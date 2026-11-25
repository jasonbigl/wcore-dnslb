<?php

/**
 * 在真实 EC2 上实测“把弹性 IP 从旧实例挪到新实例”（替换节点时沿用旧弹性 IP）：
 * 挪动时新连接中断多久、已建立的连接怎么断、旧实例之后还有没有公网 IPv4、能否出网。
 * 只做测量：不调用任何 Route 53 / Cloudflare 接口，不修改安全组和子网，只操作自己创建的实例和弹性 IP。
 *
 * 会创建 3 台实例和 1 个弹性 IP，约 15 分钟后删除（费用约 1 美分）：
 *   X  旧节点：按 elastic_ip 的方式建机（不带自动公网 IP + 弹性 IP）
 *   Y  替补：带自动公网 IP 建机，不申请弹性 IP
 *   P  探测机：在 AWS 内以固定间隔探测弹性 IP（本机到公网如果经过代理，时间和连接行为都量不准）
 *
 * 用法：
 *   php tools/verify-ec2-eip-move.php --region <区域> --ami <AMI> --subnet <子网> --sg <安全组>
 *       [--type t3.micro] [--service dnslb-verify] [--rounds 6] [--interval-ms 100] [--out <目录>]
 *   php tools/verify-ec2-eip-move.php --analyze <目录>     用保存的原始数据重新生成报告，不访问 AWS
 *   php tools/verify-ec2-eip-move.php --dump-agent         输出测试机上运行的程序
 *
 * 密钥读取环境变量 AWS_KEY、AWS_SECRET，未设置时读取仓库根目录的 .env。
 * AMI 需要自带 python3（Debian / Ubuntu 的官方镜像都有）；安全组要对公网开放 80 端口；子网必须是公有子网。
 * --service 是写入 dnslb:service 标签的服务名，默认 dnslb-verify，不会和正式服务混在一起。
 */

/**
 * 测试机上运行的程序（只用标准库）：一个小 HTTP 服务，加上由 /p/* 控制的探测器。
 */
function eip_move_agent(): string
{
    return <<<'EIPMOVE_AGENT_PY'
#!/usr/bin/env python3
import http.server, json, os, socket, threading, time, urllib.parse, urllib.request

PORT = int(os.environ.get('EIPMOVE_PORT', '80'))
EGRESS = os.environ.get('EIPMOVE_EGRESS', '')
LOCK = threading.Lock()
LOG = []
RESULTS = []
PROBES = {}
now = time.time

_gai = socket.getaddrinfo
def _gai4(host, port, family=0, type=0, proto=0, flags=0):
    return _gai(host, port, socket.AF_INET, type, proto, flags)
socket.getaddrinfo = _gai4

def log(kind, text):
    with LOCK:
        LOG.append('%s %.3f %s' % (kind, now(), text))

def record(rec):
    rec['t1'] = round(now(), 4)
    with LOCK:
        RESULTS.append(rec)

def kind_of(e):
    if isinstance(e, socket.timeout): return 'timeout'
    if isinstance(e, ConnectionResetError): return 'reset'
    if isinstance(e, ConnectionRefusedError): return 'refused'
    if isinstance(e, BrokenPipeError): return 'pipe'
    if isinstance(e, EOFError): return 'eof'
    if isinstance(e, OSError): return 'os%s' % e.errno
    return type(e).__name__

def imds(path):
    for _ in range(5):
        try:
            req = urllib.request.Request('http://169.254.169.254/latest/api/token', method='PUT',
                                         headers={'X-aws-ec2-metadata-token-ttl-seconds': '300'})
            token = urllib.request.urlopen(req, timeout=2).read().decode()
            req = urllib.request.Request('http://169.254.169.254/latest/meta-data/' + path,
                                         headers={'X-aws-ec2-metadata-token': token})
            return urllib.request.urlopen(req, timeout=2).read().decode().strip()
        except Exception:
            time.sleep(1)
    return 'unknown'

def read_response(s):
    buf = b''
    while b'\r\n\r\n' not in buf:
        chunk = s.recv(65536)
        if not chunk: raise EOFError()
        buf += chunk
    head, _, body = buf.partition(b'\r\n\r\n')
    length = 0
    for line in head.split(b'\r\n')[1:]:
        k, _, v = line.partition(b':')
        if k.strip().lower() == b'content-length': length = int(v)
    while len(body) < length:
        chunk = s.recv(65536)
        if not chunk: raise EOFError()
        body += chunk
    return body[:length]

def http_get(ip, port, path, timeout):
    s = socket.create_connection((ip, port), timeout=timeout)
    try:
        s.sendall(('GET %s HTTP/1.1\r\nHost: eipmove\r\nConnection: close\r\n\r\n' % path).encode())
        return read_response(s)
    finally:
        s.close()

def ticks(interval, stop):
    nxt = now()
    while not stop.is_set():
        yield
        nxt += interval
        delay = nxt - now()
        if delay > 0: stop.wait(delay)
        else: nxt = now()

def fresh_once(name, ip, port, seq, timeout):
    rec = {'m': 'fresh', 'n': name, 'seq': seq, 't0': round(now(), 4)}
    stage, s = 'connect', None
    try:
        s = socket.create_connection((ip, port), timeout=timeout)
        rec['tc'] = round(now(), 4)
        stage = 'read'
        s.sendall(('GET /id?seq=%d HTTP/1.1\r\nHost: eipmove\r\nConnection: close\r\n\r\n' % seq).encode())
        body = read_response(s).decode().split()
        rec['r'], rec['srv'] = body[0], float(body[1])
    except Exception as e:
        rec['r'], rec['err'] = '!', stage + '-' + kind_of(e)
    finally:
        if s is not None: s.close()
    record(rec)

def run_fresh(name, ip, port, interval, timeout, stop):
    seq = 0
    for _ in ticks(interval, stop):
        seq += 1
        threading.Thread(target=fresh_once, args=(name, ip, port, seq, timeout), daemon=True).start()

def run_ka(name, ip, port, interval, timeout, stop):
    seq, s = 0, None
    for _ in ticks(interval, stop):
        seq += 1
        rec = {'m': 'ka', 'n': name, 'seq': seq, 't0': round(now(), 4), 'new': s is None}
        stage = 'connect'
        try:
            if s is None:
                s = socket.create_connection((ip, port), timeout=timeout)
            stage = 'read'
            s.sendall(('GET /ka?seq=%d HTTP/1.1\r\nHost: eipmove\r\n\r\n' % seq).encode())
            body = read_response(s).decode().split()
            rec['r'], rec['srv'] = body[0], float(body[1])
        except Exception as e:
            rec['r'], rec['err'] = '!', stage + '-' + kind_of(e)
            if s is not None: s.close()
            s = None
        record(rec)
    if s is not None: s.close()

def run_stream(name, ip, port, idle, stop):
    rec = {'m': 'stream', 'n': name, 't0': round(now(), 4), 'lines': 0, 'end': 'stopped'}
    s = None
    try:
        s = socket.create_connection((ip, port), timeout=2)
        s.settimeout(idle)
        s.sendall(b'GET /stream HTTP/1.1\r\nHost: eipmove\r\nConnection: close\r\n\r\n')
        while not stop.is_set():
            chunk = s.recv(65536)
            if not chunk:
                rec['end'] = 'eof'
                break
            rec['tl'] = round(now(), 4)
            rec['lines'] += chunk.count(b'\n')
            rec['last'] = chunk.decode(errors='replace').strip().split('\n')[-1][:80]
    except Exception as e:
        rec['end'] = kind_of(e)
    finally:
        if s is not None: s.close()
    record(rec)

def run_egress(ip, port):
    for _ in ticks(0.25, threading.Event()):
        t0 = now()
        try:
            r = http_get(ip, port, '/whoami', 1.0).decode().strip()
        except Exception as e:
            r = '!' + kind_of(e)
        log('out', '%.3f %s' % (t0, r))

def run_checkip():
    while True:
        t0 = now()
        try:
            r = urllib.request.urlopen('https://checkip.amazonaws.com', timeout=3).read().decode().strip()
        except Exception as e:
            r = '!' + type(e).__name__
        log('chk', '%.3f %s' % (t0, r))
        time.sleep(5)

def stop_probes(key=None):
    with LOCK:
        keys = [k for k in PROBES if key is None or k == key or k.startswith(key + '/')]
        for k in keys:
            PROBES.pop(k).set()
    return len(keys)

def start_probe(q):
    name, mode = q['name'], q.get('mode', 'fresh')
    key = name + '/' + mode
    stop_probes(key)
    stop = threading.Event()
    ip, port = q['ip'], int(q.get('port', PORT))
    interval, timeout = float(q.get('interval', 100)) / 1000, float(q.get('timeout', 1000)) / 1000
    if mode == 'fresh':
        target, args = run_fresh, (name, ip, port, interval, timeout, stop)
    elif mode == 'ka':
        target, args = run_ka, (name, ip, port, interval, timeout, stop)
    elif mode == 'stream':
        target, args = run_stream, (name, ip, port, float(q.get('idle', 20)), stop)
    else:
        raise ValueError(mode)
    with LOCK:
        PROBES[key] = stop
    threading.Thread(target=target, args=args, daemon=True).start()
    return key

class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'
    timeout = 30

    def log_message(self, *args):
        pass

    def reply(self, text, code=200, close=True):
        body = text.encode()
        self.send_response(code)
        self.send_header('Content-Type', 'text/plain')
        self.send_header('Content-Length', str(len(body)))
        if close:
            self.send_header('Connection', 'close')
            self.close_connection = True
        self.end_headers()
        self.wfile.write(body)

    def stream(self):
        self.send_response(200)
        self.send_header('Content-Type', 'text/plain')
        self.send_header('Connection', 'close')
        self.end_headers()
        self.close_connection = True
        end, i = 'done', 0
        try:
            for i in range(1800):
                self.wfile.write(('%s %.3f %d\n' % (IID, now(), i)).encode())
                time.sleep(0.1)
        except Exception as e:
            end = kind_of(e)
        log('evt', 'stream-end %s lines=%d peer=%s' % (end, i, self.client_address[0]))

    def do_GET(self):
        url = urllib.parse.urlsplit(self.path)
        q = dict(urllib.parse.parse_qsl(url.query))
        peer = self.client_address[0]
        try:
            if url.path in ('/id', '/ka'):
                self.reply('%s %.6f %s\n' % (IID, now(), peer), close=url.path == '/id')
            elif url.path == '/whoami':
                self.reply(peer + '\n')
            elif url.path == '/log':
                with LOCK:
                    lines = LOG[int(q.get('since', 0)):]
                self.reply('\n'.join(lines) + '\n' if lines else '')
            elif url.path == '/stream':
                self.stream()
            elif url.path == '/p/start':
                self.reply(start_probe(q) + '\n')
            elif url.path == '/p/stop':
                self.reply('%d\n' % stop_probes(q.get('name')))
            elif url.path == '/p/results':
                with LOCK:
                    recs = RESULTS[int(q.get('since', 0)):]
                self.reply(json.dumps(recs))
            elif url.path == '/p/fetch':
                self.reply(http_get(q['ip'], int(q.get('port', PORT)), q.get('path', '/id'), 5).decode(errors='replace'))
            else:
                self.reply('not found\n', 404)
        except Exception as e:
            try:
                self.reply('error: %s: %s\n' % (type(e).__name__, e), 502)
            except Exception:
                pass

class Server(http.server.ThreadingHTTPServer):
    daemon_threads = True
    request_queue_size = 256

IID = os.environ.get('EIPMOVE_ID') or imds('instance-id')
if EGRESS:
    host, _, port = EGRESS.partition(':')
    threading.Thread(target=run_egress, args=(host, int(port or 80)), daemon=True).start()
    threading.Thread(target=run_checkip, daemon=True).start()
Server(('', PORT), Handler).serve_forever()
EIPMOVE_AGENT_PY;
}

/**
 * 本机经公网（可能经过代理）低频探测弹性 IP，作为探测机结果的对照。由主进程启动为子进程，被终止前一直运行。
 */
function eip_move_local_probe(string $ip, string $file): void
{
    $out = fopen($file, 'ab');
    $ch = curl_init();
    while (true) {
        $t0 = microtime(true);
        curl_setopt_array($ch, [
            CURLOPT_URL => "http://{$ip}/id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => 2000,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_NOSIGNAL => true,
        ]);
        $body = curl_exec($ch);
        $ok = is_string($body) && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        fwrite($out, json_encode([
            't0' => round($t0, 3),
            't1' => round(microtime(true), 3),
            'r' => $ok ? explode(' ', trim($body))[0] : '!',
            'err' => $ok ? null : curl_error($ch),
        ]) . "\n");
        $sleep = 0.25 - (microtime(true) - $t0);
        if ($sleep > 0) {
            usleep((int) ($sleep * 1000000));
        }
    }
}

function eip_move_median(array $values): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values);
    $n = count($values);
    return $n % 2 === 1 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

function eip_move_rel(?float $seconds): string
{
    return $seconds === null ? '无' : sprintf('%+.2f 秒', $seconds);
}

/**
 * 每台实例的时钟与探测机时钟的差（实例 − 探测机），用探测应答里的服务端时间估算。
 *
 * @return array<string,float> 实例 ID => 秒
 */
function eip_move_offsets(array $records, float $from, float $to): array
{
    $samples = [];
    foreach ($records as $r) {
        if (isset($r['srv']) && $r['m'] === 'fresh' && $r['t0'] >= $from && $r['t0'] <= $to) {
            $samples[$r['r']][] = $r['srv'] - ($r['t0'] + $r['t1']) / 2;
        }
    }
    return array_map('eip_move_median', $samples);
}

/**
 * 把一台实例的出网记录合并成连续的区间（时间换算到探测机时钟，相对于调用 AssociateAddress 的时刻）。
 *
 * @return string[] 每个区间一行
 */
function eip_move_egress(string $log, string $kind, float $offset, float $from, float $to, float $zero): array
{
    $segments = [];
    foreach (explode("\n", $log) as $line) {
        $p = explode(' ', trim($line));
        if (count($p) < 4 || $p[0] !== $kind) {
            continue;
        }
        // 每行是“类型 完成时间 开始时间 结果”。checkip 的一次请求会依次尝试多个地址，可能持续几十秒，按完成时间算
        $t = (float) $p[$kind === 'chk' ? 1 : 2] - $offset;
        if ($t < $from || $t > $to) {
            continue;
        }
        $last = count($segments) - 1;
        if ($last >= 0 && $segments[$last][2] === $p[3]) {
            $segments[$last][1] = $t;
            $segments[$last][3]++;
        } else {
            $segments[] = [$t, $t, $p[3], 1];
        }
    }
    $lines = [];
    foreach ($segments as $s) {
        $value = $s[2][0] === '!' ? '失败（' . substr($s[2], 1) . '）' : "出口 IP {$s[2]}";
        $lines[] = sprintf('%+.1f ~ %+.1f 秒 %s，%d 次', $s[0] - $zero, $s[1] - $zero, $value, $s[3]);
    }
    return $lines;
}

/**
 * 分析一次挪动，返回要打印的行和汇总数字。
 *
 * @param array $meta    ids、p_off（探测机时钟 − 本机时钟）、interval 等
 * @param array $round   本次挪动：from、to、a0、a1（本机时钟）、end、changes ...
 * @param array $records 探测机的全部记录
 * @param array<string,string> $logs  X / Y 的日志全文
 * @param array[] $local 本机对照探测的记录
 * @return array{0: string[], 1: array<string,mixed>}
 */
function eip_move_analyze(array $meta, array $round, array $records, array $logs, array $local): array
{
    $ids = $meta['ids'];
    $ap0 = $round['a0'] + $meta['p_off'];
    $end = $round['end'] + $meta['p_off'];
    $old = $ids[$round['from']];
    $new = $ids[$round['to']];
    $pick = static function (string $mode, string $name) use ($records, $ap0, $end): array {
        $found = array_values(array_filter($records, static function (array $r) use ($mode, $name, $ap0, $end): bool {
            return $r['m'] === $mode && $r['n'] === $name && $r['t0'] >= $ap0 - 3 && $r['t0'] <= $end;
        }));
        usort($found, static function (array $a, array $b): int {
            return $a['t0'] <=> $b['t0'];
        });
        return $found;
    };
    $lines = [];
    $sum = ['k' => $round['k'], 'move' => "{$round['from']} → {$round['to']}", 'api' => round($round['a1'] - $round['a0'], 2)];

    $lines[] = sprintf(
        'AssociateAddress 耗时 %.2f 秒%s',
        $round['a1'] - $round['a0'],
        isset($round['first_error']) ? "；不带 AllowReassociation 被拒绝：{$round['first_error']}" : ($round['allow'] ? '（带 AllowReassociation）' : '（不带 AllowReassociation）')
    );

    // 新连接
    $fresh = $pick('fresh', 'E');
    $firstNew = null;
    foreach ($fresh as $r) {
        if ($r['r'] === $new) {
            $firstNew = $r['t0'];
            break;
        }
    }
    $lastOld = null;
    $errors = [];
    foreach ($fresh as $r) {
        if ($r['r'] === $old) {
            $lastOld = $r['t0'];
        } elseif ($r['r'] === '!') {
            $errors[$r['err']] = ($errors[$r['err']] ?? 0) + 1;
        }
    }
    // 切换不是一瞬间完成的：有一段时间新旧实例交替应答、部分连接建不起来。
    // 切换窗口 = 第一次不是旧实例应答 ~ 最后一次不是新实例应答；与前一次异常相隔超过 3 秒的算作之后的零星失败
    $step = $meta['interval'] / 1000;
    $windowFrom = null;
    $windowTo = null;
    $inWindow = ['old' => 0, 'new' => 0, 'fail' => 0];
    $stray = [];
    $timeline = '';
    foreach ($fresh as $r) {
        if ($windowFrom === null) {
            if ($r['r'] === $old) {
                continue;
            }
            $windowFrom = $windowTo = $r['t0'];
        } elseif ($r['r'] !== $new) {
            if ($r['t0'] - $windowTo > 3) {
                $stray[] = sprintf('%+.1f', $r['t0'] - $ap0);
                continue;
            }
            $windowTo = $r['t0'];
        }
    }
    foreach ($fresh as $r) {
        if ($windowFrom !== null && $r['t0'] >= $windowFrom - 3 * $step && $r['t0'] <= $windowTo + 3 * $step) {
            $timeline .= $r['r'] === $old ? 'o' : ($r['r'] === $new ? 'N' : 'x');
        }
        if ($windowFrom !== null && $r['t0'] >= $windowFrom && $r['t0'] <= $windowTo) {
            $inWindow[$r['r'] === $old ? 'old' : ($r['r'] === $new ? 'new' : 'fail')]++;
        }
    }
    $window = $windowFrom === null ? null : $windowTo - $windowFrom + $step;
    $errorText = $errors === [] ? '' : '（' . implode('，', array_map(static function ($k, $v): string {
        return "{$k} ×{$v}";
    }, array_keys($errors), $errors)) . '）';
    $lines[] = sprintf(
        '新连接（探测机，每 %d 毫秒，共 %d 次）：切换窗口 %s ~ %s，持续 %s',
        $meta['interval'],
        count($fresh),
        eip_move_rel($windowFrom === null ? null : $windowFrom - $ap0),
        eip_move_rel($windowTo === null ? null : $windowTo - $ap0),
        $window === null ? '无法计算' : sprintf('%.1f 秒', $window)
    );
    $lines[] = sprintf(
        '  窗口内 %d 次探测：旧实例应答 %d，新实例应答 %d，失败 %d%s；窗口之后的零星失败 %d 次%s',
        array_sum($inWindow),
        $inWindow['old'],
        $inWindow['new'],
        $inWindow['fail'],
        $errorText,
        count($stray),
        $stray === [] ? '' : '（' . implode('、', $stray) . ' 秒）'
    );
    $lines[] = "  时间线（o 旧实例，N 新实例，x 失败，每格 {$meta['interval']} 毫秒，前后各多 3 格）：{$timeline}";
    $sum += [
        'last_old' => $lastOld === null ? null : round($lastOld - $ap0, 2),
        'first_new' => $firstNew === null ? null : round($firstNew - $ap0, 2),
        'window_from' => $windowFrom === null ? null : round($windowFrom - $ap0, 2),
        'window_to' => $windowTo === null ? null : round($windowTo - $ap0, 2),
        'window' => $window === null ? null : round($window, 2),
        'in_window' => $inWindow,
        'stray_fails' => $stray,
        'timeline' => $timeline,
        'errors' => $errors,
    ];

    // keep-alive 连接
    $ka = $pick('ka', 'E');
    $fail = null;
    $recover = null;
    $kaFails = 0;
    foreach ($ka as $r) {
        if ($r['r'] === '!') {
            $kaFails++;
            $fail = $fail ?? $r;
        } elseif ($fail !== null && $recover === null) {
            $recover = $r;
        }
    }
    if ($fail === null) {
        $lines[] = 'keep-alive 连接：没有失败的请求（共 ' . count($ka) . ' 次）';
    } else {
        $lines[] = sprintf(
            'keep-alive 连接：%s 发出的请求失败（%s，%.3f 秒后返回），共失败 %d 次；%s',
            eip_move_rel($fail['t0'] - $ap0),
            $fail['err'],
            $fail['t1'] - $fail['t0'],
            $kaFails,
            $recover === null ? '之后没有恢复' : sprintf('%s 恢复（%s，由%s实例应答）', eip_move_rel($recover['t0'] - $ap0), $recover['new'] ? '新建连接' : '原连接', $recover['r'] === $new ? '新' : '旧')
        );
        $sum['ka'] = ['at' => round($fail['t0'] - $ap0, 2), 'err' => $fail['err'], 'took' => round($fail['t1'] - $fail['t0'], 3), 'fails' => $kaFails,
            'recover' => $recover === null ? null : round($recover['t0'] - $ap0, 2)];
    }

    // 接收中的长连接
    foreach ($records as $r) {
        if ($r['m'] === 'stream' && $r['n'] === "S{$round['k']}") {
            $lines[] = sprintf(
                '接收中的长连接：共收到 %d 行，最后一行在 %s，结束方式 %s（%s）',
                $r['lines'],
                eip_move_rel(isset($r['tl']) ? $r['tl'] - $ap0 : null),
                $r['end'],
                eip_move_rel($r['t1'] - $ap0)
            );
            $sum['stream'] = ['last' => isset($r['tl']) ? round($r['tl'] - $ap0, 2) : null, 'end' => $r['end'], 'ended' => round($r['t1'] - $ap0, 2)];
        }
    }

    // 替补原来的自动公网 IP
    $temp = $pick('fresh', 'T');
    if ($temp !== []) {
        $lastOk = null;
        $firstFail = null;
        $okAfter = 0;
        foreach ($temp as $r) {
            if ($r['r'] !== '!') {
                $lastOk = $r['t0'];
                $okAfter += $firstFail !== null ? 1 : 0;
            } elseif ($firstFail === null) {
                $firstFail = $r;
            }
        }
        $lines[] = sprintf(
            '替补原来的自动公网 IP：最后一次应答 %s，%s',
            eip_move_rel($lastOk === null ? null : $lastOk - $ap0),
            $firstFail === null ? '一直可以访问' : sprintf('%s 起失败（%s），之后又成功 %d 次', eip_move_rel($firstFail['t0'] - $ap0), $firstFail['err'], $okAfter)
        );
        $sum['temp_ip'] = ['last_ok' => $lastOk === null ? null : round($lastOk - $ap0, 2), 'first_fail' => $firstFail === null ? null : round($firstFail['t0'] - $ap0, 2)];
    }

    // 旧实例之后拿到的公网 IP
    $again = $pick('fresh', "N{$round['k']}");
    if ($again !== []) {
        $firstOk = null;
        foreach ($again as $r) {
            if ($r['r'] !== '!') {
                $firstOk = $r;
                break;
            }
        }
        $lines[] = sprintf(
            '旧实例的新公网 IP %s：%s',
            $round['new_ip'] ?? '',
            $firstOk === null ? '探测不通' : sprintf('%s 起可以访问（由%s应答）', eip_move_rel($firstOk['t0'] - $ap0), $firstOk['r'] === $old ? '旧实例' : $firstOk['r'])
        );
        $sum['new_ip'] = ['ip' => $round['new_ip'] ?? null, 'reachable' => $firstOk === null ? null : round($firstOk['t0'] - $ap0, 2)];
    }

    // DescribeInstances 看到的地址变化
    foreach ($round['changes'] as $c) {
        $lines[] = sprintf('DescribeInstances %s：%s 的 %s 由 %s 变为 %s', eip_move_rel($c['t'] - $round['a0']), $c['who'], $c['field'], $c['from'] ?? '无', $c['to'] ?? '无');
    }
    $sum['changes'] = array_map(static function (array $c) use ($round): array {
        return ['at' => round($c['t'] - $round['a0'], 1)] + $c;
    }, $round['changes']);

    // 出网
    // 只用这次挪动前后的样本：实例开机后校时可能让时钟跳变
    $offsets = eip_move_offsets($records, $ap0 - 30, $end);
    foreach ([$round['from'] => '旧实例', $round['to'] => '新实例'] as $who => $label) {
        $offset = $offsets[$ids[$who]] ?? 0.0;
        $out = eip_move_egress($logs[$who] ?? '', 'out', $offset, $ap0 - 3, $end, $ap0);
        $chk = eip_move_egress($logs[$who] ?? '', 'chk', $offset, $ap0 - 6, $end, $ap0);
        $lines[] = "{$label} {$who} 出网（每 0.25 秒访问探测机的公网 IP）：" . ($out === [] ? '没有记录' : '');
        foreach (array_slice($out, 0, 12) as $line) {
            $lines[] = "  {$line}";
        }
        if (count($out) > 12) {
            $lines[] = '  ……共 ' . count($out) . ' 段';
        }
        $lines[] = "{$label} {$who} 出网（每 5 秒访问 checkip.amazonaws.com）：" . ($chk === [] ? '没有记录' : implode('；', array_slice($chk, 0, 8)));
        $sum['egress'][$who] = ['probe' => $out, 'checkip' => $chk];
    }

    // 本机对照
    $lLastOld = null;
    $lFirstNew = null;
    $lFails = 0;
    foreach ($local as $r) {
        if ($r['r'] === $new && $lFirstNew === null) {
            $lFirstNew = $r['t0'];
        } elseif ($r['r'] === $old && $lFirstNew === null) {
            $lLastOld = $r['t0'];
        } elseif ($r['r'] === '!') {
            $lFails++;
        }
    }
    $lines[] = sprintf(
        '本机对照（经公网，共 %d 次）：最后一次旧实例 %s，第一次新实例 %s，失败 %d 次',
        count($local),
        eip_move_rel($lLastOld === null ? null : $lLastOld - $round['a0']),
        eip_move_rel($lFirstNew === null ? null : $lFirstNew - $round['a0']),
        $lFails
    );
    $sum['local'] = ['last_old' => $lLastOld === null ? null : round($lLastOld - $round['a0'], 2), 'first_new' => $lFirstNew === null ? null : round($lFirstNew - $round['a0'], 2), 'fails' => $lFails];

    return [$lines, $sum];
}

/**
 * 读取保存的原始数据并打印全部挪动的报告。
 *
 * @return array[] 每次挪动的汇总
 */
function eip_move_report(string $dir): array
{
    $meta = json_decode((string) file_get_contents("{$dir}/meta.json"), true);
    $records = json_decode((string) file_get_contents("{$dir}/records.json"), true);
    $logs = ['X' => (string) @file_get_contents("{$dir}/X.log"), 'Y' => (string) @file_get_contents("{$dir}/Y.log")];
    $summary = [];
    foreach ($meta['rounds'] as $round) {
        $local = [];
        foreach (is_file("{$dir}/local-{$round['k']}.jsonl") ? file("{$dir}/local-{$round['k']}.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $local[] = json_decode($line, true);
        }
        [$lines, $sum] = eip_move_analyze($meta, $round, $records, $logs, $local);
        echo "\n第 {$round['k']} 次挪动：{$round['from']} → {$round['to']}\n";
        foreach ($lines as $line) {
            echo "  {$line}\n";
        }
        $summary[] = $sum;
    }
    $windows = array_values(array_filter(array_column($summary, 'window'), static function ($v): bool {
        return $v !== null;
    }));
    if ($windows !== []) {
        $fails = array_map(static function (array $s): int {
            return $s['in_window']['fail'];
        }, $summary);
        printf(
            "\n切换窗口（%d 次）：最短 %.1f 秒，中位 %.1f 秒，最长 %.1f 秒；窗口内失败的探测 %d ~ %d 次（探测间隔 %d 毫秒，连接超时 1 秒）\n相对于调用接口的时间用本机时钟换算，误差 ±%.2f 秒\n",
            count($windows),
            min($windows),
            eip_move_median($windows),
            max($windows),
            min($fails),
            max($fails),
            $meta['interval'],
            $meta['p_rtt'] / 2
        );
    }
    file_put_contents("{$dir}/summary.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    return $summary;
}

if (($argv[1] ?? '') === '--local-probe') {
    eip_move_local_probe((string) $argv[2], (string) $argv[3]);
    exit(0);
}
if (($argv[1] ?? '') === '--dump-agent') {
    echo eip_move_agent(), "\n";
    exit(0);
}
if (($argv[1] ?? '') === '--analyze') {
    eip_move_report(rtrim((string) ($argv[2] ?? ''), '/'));
    exit(0);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/env.php';

use Wcore\Dnslb\Application;
use Wcore\Dnslb\Aws\AwsException;
use Wcore\Dnslb\Config\Config;
use Wcore\Dnslb\Provider\Ec2Provider;
use Wcore\Dnslb\Provider\Instance;
use Wcore\Dnslb\Provider\ProviderInterface;
use Wcore\Dnslb\Support\StreamLogger;

$options = getopt('', ['region:', 'ami:', 'subnet:', 'sg:', 'type:', 'service:', 'rounds:', 'interval-ms:', 'out:']);
$region = $options['region'] ?? null;
$ami = $options['ami'] ?? null;
$subnet = $options['subnet'] ?? null;
$sg = $options['sg'] ?? null;
$service = $options['service'] ?? 'dnslb-verify';
$rounds = max(1, (int) ($options['rounds'] ?? 6));
$interval = max(20, (int) ($options['interval-ms'] ?? 100));
$key = dnslb_env('AWS_KEY');
$secret = dnslb_env('AWS_SECRET');
if ($region === null || $ami === null || $subnet === null || $sg === null || !$key || !$secret) {
    fwrite(STDERR, "Usage: php tools/verify-ec2-eip-move.php --region <region> --ami <ami-id> --subnet <subnet-id> --sg <sg-id> [--type t3.micro] [--service dnslb-verify] [--rounds 6] [--interval-ms 100] [--out <dir>]\n");
    if (!$key || !$secret) {
        fwrite(STDERR, "Missing AWS_KEY / AWS_SECRET (environment variables or .env in the repository root)\n");
    }
    exit(2);
}
$suffix = substr(bin2hex(random_bytes(4)), 0, 6);
$outDir = rtrim($options['out'] ?? (sys_get_temp_dir() . "/eip-move-{$suffix}"), '/');
if (!is_dir($outDir) && !mkdir($outDir, 0700, true)) {
    fwrite(STDERR, "Cannot create {$outDir}\n");
    exit(2);
}

$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
};
$say = static function (string $message): void {
    echo '[' . date('H:i:s') . "] {$message}\n";
};
if (function_exists('pcntl_async_signals')) {
    // 被中断时也要走到 finally 里的清理
    pcntl_async_signals(true);
    $interrupt = static function (int $signal): void {
        throw new RuntimeException("interrupted by signal {$signal}");
    };
    pcntl_signal(SIGINT, $interrupt);
    pcntl_signal(SIGTERM, $interrupt);
}

$makeApp = static function (bool $ipv6) use ($service, $key, $secret, $region, $ami, $subnet, $sg, $options): Application {
    $launch = [
        'provider' => 'aws',
        'region' => $region,
        'instance_type' => $options['type'] ?? 't3.micro',
        'ami' => $ami,
        'subnet_id' => $subnet,
        'security_group_ids' => array_values((array) $sg),
    ];
    // DNS 不会被访问，这里只是为了通过配置校验
    $config = Config::fromArray([
        'service' => $service,
        'state' => ':memory:',
        'aws' => ['key' => $key, 'secret' => $secret],
        'providers' => ['aws' => ['driver' => 'ec2']],
        'dns' => ['zone_id' => 'Z0000000000000', 'name' => 'dnslb-verify.invalid', 'ipv6' => $ipv6],
        'user_data' => ['template' => 'cloud-init.yaml', 'vars' => [
            'cert_center_url' => 'https://example.invalid',
            'grafana_remote_write_url' => 'https://example.invalid',
            'grafana_username' => 'unused',
            'grafana_write_token' => 'unused',
        ]],
        // launch[0]：现在 elastic_ip 的建机方式；launch[1]：带自动公网 IP
        'pools' => ['verify' => ['latency_region' => $region, 'max' => 1, 'launch' => [$launch + ['elastic_ip' => true], $launch]]],
    ], (string) realpath(__DIR__ . '/../examples'));
    return new Application($config, 'verify', false, ['logger' => new StreamLogger(null, 'warning', 'verify')]);
};

$app = $makeApp(false);
$ec2 = $app->providers()->ec2Client();
$subnetInfo = $ec2->describeSubnet($region, $subnet);
if ($subnetInfo === null) {
    fwrite(STDERR, "Subnet {$subnet} not found in {$region}\n");
    exit(2);
}
if ($subnetInfo['ipv6']) {
    $app = $makeApp(true);
    $ec2 = $app->providers()->ec2Client();
}
/** @var Ec2Provider $provider */
$provider = $app->providers()->get('aws');
$specs = $app->config()->pools['verify']->launch;
$tags = [ProviderInterface::TAG_SERVICE => $service, ProviderInterface::TAG_POOL => 'verify'];
$nodes = ['P' => "{$service}-move-{$suffix}-p", 'X' => "{$service}-move-{$suffix}-x", 'Y' => "{$service}-move-{$suffix}-y"];
$userData = static function (string $egress): string {
    return "#!/bin/bash\nmkdir -p /opt/eipmove\ncat > /opt/eipmove/agent.py <<'EIPMOVE_AGENT'\n" . eip_move_agent() . "\nEIPMOVE_AGENT\n"
        . "systemd-run --unit=eipmove --setenv=EIPMOVE_EGRESS={$egress} /usr/bin/python3 /opt/eipmove/agent.py"
        . " || (EIPMOVE_EGRESS={$egress} nohup /usr/bin/python3 /opt/eipmove/agent.py >/var/log/eipmove.log 2>&1 &)\n";
};

// 开始前：标签下不能有残留，区域内弹性 IP 不能太多（测试要占 1 个）
$leftover = array_filter($provider->listManaged($service, [$region]), static function (Instance $i): bool {
    return $i->status !== Instance::GONE;
});
$leftAddresses = $provider->listAddresses($service, [$region]);
$inRegion = count($ec2->describeAddresses($region));
$say("子网 {$subnet}（{$subnetInfo['az']}，IPv6 " . ($subnetInfo['ipv6'] ? '开' : '关') . "），区域内已有 {$inRegion} 个弹性 IP，原始数据保存到 {$outDir}");
if ($leftover !== [] || $leftAddresses !== []) {
    fwrite(STDERR, "Resources tagged dnslb:service={$service} already exist in {$region}; clean them up first\n");
    exit(2);
}

$ids = [];
$alloc = null;
$localProbe = null;
$ctl = curl_init();
$pIp = null;
/** 访问探测机的控制接口；失败时返回 null */
$ptry = static function (string $path, int $timeout = 15) use (&$pIp, $ctl): ?string {
    curl_setopt_array($ctl, [CURLOPT_URL => "http://{$pIp}{$path}", CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_NOSIGNAL => true]);
    $body = curl_exec($ctl);
    return is_string($body) && curl_getinfo($ctl, CURLINFO_RESPONSE_CODE) === 200 ? $body : null;
};
$pget = static function (string $path, int $timeout = 30) use ($ptry, $ctl): string {
    for ($i = 0; $i < 5; $i++) {
        $body = $ptry($path, $timeout);
        if ($body !== null) {
            return $body;
        }
        usleep(500000);
    }
    throw new RuntimeException("Prober request {$path} failed: " . curl_error($ctl));
};
$describe = static function () use ($ec2, $region, &$ids): array {
    $result = [];
    $byId = array_flip($ids);
    foreach ($ec2->describeInstances($region, [], array_values($ids)) as $item) {
        $result[$byId[$item['id']]] = $item;
    }
    return $result;
};

try {
    // 1. 建机：探测机 P → 旧节点 X（弹性 IP）→ 替补 Y（自动公网 IP）
    $started = microtime(true);
    $p = $provider->create($specs[1], $nodes['P'], $userData(''), $tags);
    $ids['P'] = $p->id;
    for ($i = 0; $i < 30 && $p->ipv4 === null; $i++) {
        sleep(2);
        $p = $provider->get($region, $ids['P']) ?? $p;
    }
    $check($p->ipv4 !== null, "探测机 P：{$p->id}，自动公网 IP " . ($p->ipv4 ?? '无'));
    if ($p->ipv4 === null) {
        throw new RuntimeException('The prober has no public IPv4; is the subnet public?');
    }
    $pIp = $p->ipv4;

    $x = $provider->create($specs[0], $nodes['X'], $userData("{$pIp}:80"), $tags);
    $ids['X'] = $x->id;
    $eIp = null;
    for ($i = 0; $i < 24 && $eIp === null; $i++) {
        try {
            $eIp = $provider->attachAddress($region, $nodes['X'], $x->id);
        } catch (\Throwable $e) {
            sleep(5);
        }
    }
    foreach ($ec2->describeAddresses($region, [['Name' => 'tag:' . ProviderInterface::TAG_NODE, 'Value' => [$nodes['X']]]]) as $address) {
        $alloc = $address['id'];
    }
    $check($eIp !== null && $alloc !== null, "旧节点 X：{$x->id}，不带自动公网 IP，弹性 IP {$eIp}（{$alloc}）");
    if ($eIp === null || $alloc === null) {
        throw new RuntimeException('Could not associate the elastic IP with X');
    }

    $y = $provider->create($specs[1], $nodes['Y'], $userData("{$pIp}:80"), $tags);
    $ids['Y'] = $y->id;
    for ($i = 0; $i < 30 && $y->ipv4 === null; $i++) {
        sleep(2);
        $y = $provider->get($region, $ids['Y']) ?? $y;
    }
    $tIp = $y->ipv4;
    $check($tIp !== null, "替补 Y：{$y->id}，自动公网 IP " . ($tIp ?? '无'));
    if ($tIp === null) {
        throw new RuntimeException('Y has no public IPv4');
    }

    // 2. 等三台的服务都起来（X、Y 经探测机走内网访问，之后不管它们有没有公网 IP 都能取日志）
    $state = $describe();
    $private = ['X' => $state['X']['private_ipv4'], 'Y' => $state['Y']['private_ipv4']];
    $ready = false;
    for ($i = 0; $i < 100 && !$ready; $i++) {
        $ready = $ptry('/id', 5) !== null
            && $ptry("/p/fetch?ip={$private['X']}&path=/id", 8) !== null
            && $ptry("/p/fetch?ip={$private['Y']}&path=/id", 8) !== null;
        if (!$ready) {
            sleep(3);
        }
    }
    $check($ready, sprintf('三台实例的测试服务都已启动（从开始建机起 %d 秒）', microtime(true) - $started));
    if (!$ready) {
        throw new RuntimeException('Test services did not come up');
    }

    // 3. 本机与探测机的时钟差：取往返最短的一次
    $pOff = 0.0;
    $pRtt = INF;
    for ($i = 0; $i < 12; $i++) {
        $l0 = microtime(true);
        $body = $ptry('/ka', 5);
        $l1 = microtime(true);
        if ($body !== null && $l1 - $l0 < $pRtt) {
            $pRtt = $l1 - $l0;
            $pOff = (float) explode(' ', $body)[1] - ($l0 + $l1) / 2;
        }
    }
    $say(sprintf('探测机时钟 − 本机时钟 = %+.3f 秒（控制请求往返最短 %.3f 秒，误差不超过一半）', $pOff, $pRtt));

    // 4. 基线：探测弹性 IP（新连接、keep-alive）和 Y 的自动公网 IP
    $pget("/p/start?name=E&ip={$eIp}&mode=fresh&interval={$interval}&timeout=1000");
    $pget("/p/start?name=E&ip={$eIp}&mode=ka&interval={$interval}&timeout=1000");
    $pget("/p/start?name=T&ip={$tIp}&mode=fresh&interval={$interval}&timeout=1000");
    sleep(10);
    $records = json_decode($pget('/p/results'), true);
    $baseline = ['E' => [0, 0, []], 'T' => [0, 0, []]];
    foreach ($records as $r) {
        if ($r['m'] !== 'fresh' || !isset($baseline[$r['n']])) {
            continue;
        }
        $baseline[$r['n']][0]++;
        if ($r['r'] !== '!') {
            $baseline[$r['n']][1]++;
            $baseline[$r['n']][2][] = ($r['t1'] - $r['t0']) * 1000;
        }
    }
    foreach ($baseline as $name => $b) {
        $check($b[0] > 0 && $b[1] >= $b[0] * 0.95, sprintf(
            '基线 %s：%d 次探测成功 %d 次，单次请求中位 %.1f 毫秒',
            $name === 'E' ? "弹性 IP {$eIp}" : "Y 的自动公网 IP {$tIp}",
            $b[0],
            $b[1],
            eip_move_median($b[2]) ?? 0
        ));
    }
    if ($baseline['E'][1] < $baseline['E'][0] * 0.95 || $baseline['E'][0] === 0) {
        throw new RuntimeException('Baseline probing of the elastic IP is not reliable; not moving it');
    }

    $meta = [
        'region' => $region, 'subnet' => $subnetInfo, 'ids' => $ids, 'nodes' => $nodes, 'eip' => ['id' => $alloc, 'ip' => $eIp], 't_ip' => $tIp,
        'p_ip' => $pIp, 'private' => $private, 'p_off' => $pOff, 'p_rtt' => $pRtt, 'interval' => $interval, 'rounds' => [],
    ];
    $logs = ['X' => '', 'Y' => ''];
    $logLines = ['X' => 0, 'Y' => 0];
    $summary = [];
    $holder = 'X';
    $allow = false;
    $last = [];
    foreach ($describe() as $who => $item) {
        $last[$who] = ['ipv4' => $item['ipv4'], 'ipv6' => $item['ipv6']];
        $say("{$who}：公网 IPv4 " . ($item['ipv4'] ?? '无') . '，IPv6 ' . ($item['ipv6'] ?? '无') . "，内网 {$item['private_ipv4']}");
    }

    // 5. 来回挪动
    for ($k = 1; $k <= $rounds; $k++) {
        $from = $holder;
        $to = $holder === 'X' ? 'Y' : 'X';
        $window = $k <= 2 ? 180 : 30;
        $say("第 {$k} 次挪动：{$from} → {$to}");
        $pget("/p/start?name=S{$k}&ip={$eIp}&mode=stream&idle=20");
        $localProbe = proc_open([PHP_BINARY, __FILE__, '--local-probe', $eIp, "{$outDir}/local-{$k}.jsonl"], [], $pipes);
        sleep(3);

        $round = ['k' => $k, 'from' => $from, 'to' => $to, 'allow' => $allow, 'window' => $window, 'changes' => []];
        $params = ['AllocationId' => $alloc, 'InstanceId' => $ids[$to]];
        $round['a0'] = microtime(true);
        try {
            $ec2->call($region, 'AssociateAddress', $params + ($allow ? ['AllowReassociation' => 'true'] : []));
        } catch (AwsException $e) {
            if ($allow) {
                throw $e;
            }
            // 不带 AllowReassociation 被拒绝：记下错误，带上参数重试，之后都带
            $round['first_error'] = "{$e->getErrorCode()}: {$e->getMessage()}";
            $allow = true;
            $round['allow'] = true;
            $round['a0'] = microtime(true);
            $ec2->call($region, 'AssociateAddress', $params + ['AllowReassociation' => 'true']);
        }
        $round['a1'] = microtime(true);
        $holder = $to;

        // 观察：两台实例的地址变化；旧实例拿到新的公网 IP 后让探测机探测它
        $newIpAt = null;
        $polls = 0;
        while (microtime(true) - $round['a1'] < $window) {
            $now = microtime(true);
            foreach ($describe() as $who => $item) {
                if ($who === 'P') {
                    continue;
                }
                foreach (['ipv4', 'ipv6'] as $field) {
                    if ($item[$field] !== $last[$who][$field]) {
                        $round['changes'][] = ['t' => $now, 'who' => $who, 'field' => $field, 'from' => $last[$who][$field], 'to' => $item[$field]];
                        $say(sprintf('  %+.1f 秒：%s 的 %s 由 %s 变为 %s', $now - $round['a0'], $who, $field, $last[$who][$field] ?? '无', $item[$field] ?? '无'));
                        $last[$who][$field] = $item[$field];
                    }
                }
            }
            if ($newIpAt === null && $last[$from]['ipv4'] !== null && $last[$from]['ipv4'] !== $eIp) {
                $newIpAt = $now;
                $round['new_ip'] = $last[$from]['ipv4'];
                $pget("/p/start?name=N{$k}&ip={$round['new_ip']}&mode=fresh&interval=200&timeout=1000");
            }
            // 旧实例已经拿到新 IP 并观察了一会儿，就不用等满
            if ($newIpAt !== null && $now - $newIpAt > 25 && $now - $round['a1'] > 40) {
                break;
            }
            sleep(++$polls <= 10 ? 1 : 4);
        }
        $round['end'] = microtime(true);

        proc_terminate($localProbe);
        proc_close($localProbe);
        $localProbe = null;
        $pget("/p/stop?name=S{$k}");
        $pget("/p/stop?name=N{$k}");
        if ($k === 1) {
            $pget('/p/stop?name=T');
        }
        usleep(1200000);

        // 取回数据并保存，再分析（分析出错也不丢数据，可以用 --analyze 重跑）
        $more = json_decode($pget('/p/results?since=' . count($records), 60), true);
        $records = array_merge($records, is_array($more) ? $more : []);
        foreach ($private as $who => $ip) {
            $chunk = $pget("/p/fetch?ip={$ip}&path=" . rawurlencode("/log?since={$logLines[$who]}"), 60);
            $logs[$who] .= $chunk;
            $logLines[$who] += substr_count($chunk, "\n");
            file_put_contents("{$outDir}/{$who}.log", $logs[$who]);
        }
        $meta['rounds'][] = $round;
        file_put_contents("{$outDir}/meta.json", json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        file_put_contents("{$outDir}/records.json", json_encode($records));

        $local = [];
        foreach (is_file("{$outDir}/local-{$k}.jsonl") ? file("{$outDir}/local-{$k}.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $local[] = json_decode($line, true);
        }
        [$lines, $sum] = eip_move_analyze($meta, $round, $records, $logs, $local);
        foreach ($lines as $line) {
            echo "  {$line}\n";
        }
        $summary[] = $sum;
        $check($sum['first_new'] !== null, "第 {$k} 次挪动后弹性 IP 由 {$to} 应答");
    }
    $pget('/p/stop');

    // 6. 转移归属：把弹性 IP 的节点标签改到另一个节点
    $owner = $nodes[$holder];
    $ec2->call($region, 'CreateTags', ['ResourceId' => [$alloc], 'Tag' => [
        ['Key' => ProviderInterface::TAG_NODE, 'Value' => $owner],
        ['Key' => 'Name', 'Value' => $owner],
    ]]);
    $tagged = null;
    for ($i = 0; $i < 10 && $tagged !== $owner; $i++) {
        sleep(1);
        foreach ($ec2->describeAddresses($region, [], [$alloc]) as $address) {
            $tagged = $address['tags'][ProviderInterface::TAG_NODE] ?? null;
        }
    }
    $check($tagged === $owner, "CreateTags 可以把弹性 IP 的节点标签改为 {$owner}");

    echo "\n================ 汇总 ================\n";
    eip_move_report($outDir);
} catch (\Throwable $e) {
    $check(false, get_class($e) . ': ' . $e->getMessage());
} finally {
    // 无论如何都清理：实例和弹性 IP 都在计费
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGINT, SIG_IGN);
        pcntl_signal(SIGTERM, SIG_IGN);
    }
    if (is_resource($localProbe)) {
        proc_terminate($localProbe);
    }
    echo "\n";
    $say('清理：删除实例，释放弹性 IP');
    try {
        // 已知 ID 的直接删；建机请求发出后没拿到 ID 的按节点标签再找一遍
        foreach ($ids as $id) {
            $provider->terminate($region, $id);
        }
        foreach ($nodes as $who => $nodeId) {
            $found = $provider->findByNodeId($region, $nodeId);
            if ($found !== null && $found->status !== Instance::GONE) {
                $provider->terminate($region, $found->id);
            }
        }
        // 标签可能已经改到另一个节点，按 allocation ID 和两个节点标签都释放一遍
        $released = false;
        for ($i = 0; $i < 18 && !$released; $i++) {
            try {
                if ($alloc !== null) {
                    $provider->releaseAddress($region, $alloc, true);
                }
                foreach ($nodes as $nodeId) {
                    $provider->releaseAddresses($region, $nodeId);
                }
                $released = true;
            } catch (\Throwable $e) {
                sleep(10);
            }
        }
        sleep(3);
        $leftAddresses = array_filter($provider->listAddresses($service, [$region]), static function ($address) use ($nodes): bool {
            return in_array($address->nodeId, $nodes, true);
        });
        $leftInstances = [];
        foreach ($nodes as $nodeId) {
            $found = $provider->findByNodeId($region, $nodeId);
            if ($found !== null && $found->status !== Instance::GONE) {
                $leftInstances[] = $found->id;
            }
        }
        $check($leftAddresses === [] && $leftInstances === [], '没有残留的实例和弹性 IP');
        if ($leftAddresses !== [] || $leftInstances !== []) {
            fwrite(STDERR, 'LEFTOVER, remove by hand: ' . implode(', ', array_merge($leftInstances, array_map(static function ($a): string {
                return "{$a->id} ({$a->ip})";
            }, $leftAddresses))) . "\n");
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "Cleanup failed, check instances and elastic IPs tagged dnslb:service={$service} in {$region}: {$e->getMessage()}\n");
        $failures++;
    }
}

echo $failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n";
echo "Raw data: {$outDir}\n";
exit($failures === 0 ? 0 : 1);
