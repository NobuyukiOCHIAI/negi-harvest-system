<?php
/**
 * 未完了 mid 再予測の心拍・鮮度（cron 死活）。
 */

const GF_REPREDICT_STALE_HOURS = 36;
const GF_REPREDICT_HEARTBEAT = '/home/love-media/forc_logs/repredict_heartbeat.json';

/**
 * @param array{ok:int,fail:int,total:int,finished_at?:string} $stats
 */
function gf_repredict_heartbeat_write(array $stats): void
{
    $dir = dirname(GF_REPREDICT_HEARTBEAT);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $payload = [
        'finished_at' => $stats['finished_at'] ?? date('c'),
        'ok' => (int)($stats['ok'] ?? 0),
        'fail' => (int)($stats['fail'] ?? 0),
        'total' => (int)($stats['total'] ?? 0),
        'host' => gethostname() ?: '',
    ];
    @file_put_contents(
        GF_REPREDICT_HEARTBEAT,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

/**
 * @return array{finished_at:?string,ok:int,fail:int,total:int}|null
 */
function gf_repredict_heartbeat_read(): ?array
{
    if (!is_readable(GF_REPREDICT_HEARTBEAT)) {
        return null;
    }
    $j = json_decode((string)file_get_contents(GF_REPREDICT_HEARTBEAT), true);
    if (!is_array($j)) {
        return null;
    }
    return [
        'finished_at' => isset($j['finished_at']) ? (string)$j['finished_at'] : null,
        'ok' => (int)($j['ok'] ?? 0),
        'fail' => (int)($j['fail'] ?? 0),
        'total' => (int)($j['total'] ?? 0),
    ];
}

/**
 * 未完了の最新予測行の最大 created_at。
 */
function gf_repredict_latest_open_pred_at(mysqli $link): ?string
{
    $sql = "
SELECT MAX(p.created_at) AS mx
FROM cycles c
JOIN predictions p ON p.id = (
  SELECT p2.id FROM predictions p2
  WHERE p2.cycle_id = c.id
  ORDER BY p2.created_at DESC, p2.id DESC
  LIMIT 1
)
WHERE c.harvest_end IS NULL
";
    $res = mysqli_query($link, $sql);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if ($res) {
        mysqli_free_result($res);
    }
    if (!$row || empty($row['mx'])) {
        return null;
    }
    return (string)$row['mx'];
}

function gf_repredict_open_count(mysqli $link): int
{
    $res = mysqli_query($link, 'SELECT COUNT(*) AS n FROM cycles WHERE harvest_end IS NULL');
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if ($res) {
        mysqli_free_result($res);
    }
    return (int)($row['n'] ?? 0);
}

/**
 * @return array{
 *   ok:bool,stale:bool,open_n:int,latest_pred_at:?string,
 *   heartbeat_at:?string,lag_hours:?float,message:string
 * }
 */
function gf_repredict_freshness(mysqli $link, int $staleHours = GF_REPREDICT_STALE_HOURS): array
{
    $openN = gf_repredict_open_count($link);
    $latest = gf_repredict_latest_open_pred_at($link);
    $hb = gf_repredict_heartbeat_read();
    $hbAt = $hb['finished_at'] ?? null;

    if ($openN <= 0) {
        return [
            'ok' => true,
            'stale' => false,
            'open_n' => 0,
            'latest_pred_at' => $latest,
            'heartbeat_at' => $hbAt,
            'lag_hours' => 0.0,
            'message' => '未完了サイクルなし（再予測不要）',
        ];
    }

    // 心拍とDB最新の新しい方を採用
    $candidates = [];
    if ($latest) {
        $candidates[] = strtotime($latest);
    }
    if ($hbAt) {
        $t = strtotime($hbAt);
        if ($t !== false) {
            $candidates[] = $t;
        }
    }
    $best = $candidates ? max($candidates) : null;
    if ($best === null) {
        return [
            'ok' => false,
            'stale' => true,
            'open_n' => $openN,
            'latest_pred_at' => null,
            'heartbeat_at' => null,
            'lag_hours' => null,
            'message' => "未完了{$openN}ベッドあるが再予測痕跡なし",
        ];
    }
    $lagH = round((time() - $best) / 3600.0, 1);
    $stale = $lagH > $staleHours;
    $asofText = date('Y-m-d H:i', $best);
    return [
        'ok' => !$stale,
        'stale' => $stale,
        'open_n' => $openN,
        'latest_pred_at' => $latest,
        'heartbeat_at' => $hbAt,
        'lag_hours' => $lagH,
        'message' => $stale
            ? "再予測が止まっています（最終 {$asofText} / 経過 {$lagH}h / 閾値 {$staleHours}h / 未完了 {$openN}ベッド）"
            : "再予測は新鮮です（最終 {$asofText} / 経過 {$lagH}h / 未完了 {$openN}ベッド）",
    ];
}

function gf_repredict_log(string $message, array $ctx = []): void
{
    $dir = '/home/love-media/forc_logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $file = $dir . '/repredict_' . date('Ymd') . '.log';
    $line = date('c') . ' ' . $message;
    if ($ctx) {
        $line .= ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $line .= PHP_EOL;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * alerts へ再予測停止を記録（天気と同じ data_missing + kind）。
 */
function gf_repredict_alert_upsert(mysqli $link, array $fresh): ?int
{
    if (empty($fresh['stale'])) {
        return null;
    }
    require_once __DIR__ . '/../api/json_utils.php';
    $chk = mysqli_query($link, "SHOW TABLES LIKE 'alerts'");
    $has = $chk && mysqli_num_rows($chk) > 0;
    if ($chk) {
        mysqli_free_result($chk);
    }
    if (!$has) {
        return null;
    }
    $today = date('Y-m-d');
    $kind = 'repredict_stale';
    $type = 'data_missing';
    $q = mysqli_prepare(
        $link,
        "SELECT id, payload_json FROM alerts WHERE type = ? AND date = ? ORDER BY id DESC LIMIT 8"
    );
    if ($q) {
        mysqli_stmt_bind_param($q, 'ss', $type, $today);
        mysqli_stmt_execute($q);
        $res = mysqli_stmt_get_result($q);
        while ($res && ($exist = mysqli_fetch_assoc($res))) {
            $pj = json_decode((string)($exist['payload_json'] ?? ''), true);
            if (is_array($pj) && ($pj['kind'] ?? '') === $kind) {
                mysqli_stmt_close($q);
                return (int)$exist['id'];
            }
        }
        mysqli_stmt_close($q);
    }
    $payload = encode_json([
        'kind' => $kind,
        'message' => $fresh['message'],
        'open_n' => $fresh['open_n'],
        'latest_pred_at' => $fresh['latest_pred_at'],
        'heartbeat_at' => $fresh['heartbeat_at'],
        'lag_hours' => $fresh['lag_hours'],
    ]);
    $st = mysqli_prepare(
        $link,
        "INSERT INTO alerts (date, type, payload_json, status) VALUES (?, ?, ?, 'open')"
    );
    if (!$st) {
        return null;
    }
    mysqli_stmt_bind_param($st, 'sss', $today, $type, $payload);
    mysqli_stmt_execute($st);
    $id = (int)mysqli_insert_id($link);
    mysqli_stmt_close($st);
    return $id > 0 ? $id : null;
}

/**
 * @return array{sent:bool,to:string,reason:string}
 */
function gf_repredict_alert_mail(array $fresh): array
{
    require_once __DIR__ . '/weather_ops.php';
    $to = gf_weather_alert_to();
    if ($to === '') {
        return ['sent' => false, 'to' => '', 'reason' => 'alert_to 未設定'];
    }
    if (empty($fresh['stale'])) {
        return ['sent' => false, 'to' => $to, 'reason' => 'not_stale'];
    }
    $subj = '[GreenFarm] 再予測JOB停止アラート';
    $body = $fresh['message'] . "\n"
        . 'open_n=' . $fresh['open_n'] . "\n"
        . 'latest_pred_at=' . ($fresh['latest_pred_at'] ?? 'null') . "\n"
        . 'heartbeat_at=' . ($fresh['heartbeat_at'] ?? 'null') . "\n"
        . "jobs/repredict_open_cycles.php と crontab を確認してください。\n"
        . '検知: ' . date('c') . "\n";
    $headers = 'From: noreply@love-media.sakura.ne.jp' . "\r\n"
        . 'Content-Type: text/plain; charset=UTF-8';
    $ok = @mail($to, $subj, $body, $headers);
    return ['sent' => (bool)$ok, 'to' => $to, 'reason' => $ok ? 'ok' : 'mail() failed'];
}
