<?php
/**
 * 栽培の谷シミュレーション
 *  - 収支: 出荷開始週(9/6)から 残高 += 週の供給 − 週の出荷確約（全量）
 *    過去週の供給=実収穫(ゴミ除く)、未来=未完了サイクル残を定植時予測週へ
 *  - シナリオ: 実績 / ①空き5日上限 / ②予測+X日で打ち切り(廃棄) / ①+②
 * php sql/_sim_valley.php
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/lib/gcal_shipments.php';
require_once dirname(__DIR__) . '/lib/supply_ops.php';

$today = date('Y-m-d');
$curW = gcal_week_start_sunday($today);
$shipStart = '2026-09-06';
$horizon = '2026-12-27';
$GAP = 5;
$NEW_KG = 180.0;
$GOMI = ['GOMI', 'ゴミ', 'gomi'];

function d_add(string $d, int $n): string { return date('Y-m-d', strtotime("$d +$n day")); }
function d_diff(string $a, string $b): int { return (int)round((strtotime($a) - strtotime($b)) / 86400); }
function wk(string $d): string { return gcal_week_start_sunday($d); }

// ---- cycles ----
$res = mysqli_query($link, "
SELECT c.id, b.name bed, c.plant_date, c.harvest_start, c.harvest_end,
 (SELECT p.pred_days FROM predictions p WHERE p.cycle_id=c.id
   ORDER BY CASE WHEN p.model_id LIKE '%plant_plus_w%' THEN 0 ELSE 1 END, p.created_at ASC LIMIT 1) pd_plant,
 (SELECT p.model_id FROM predictions p WHERE p.cycle_id=c.id
   ORDER BY CASE WHEN p.model_id LIKE '%plant_plus_w%' THEN 0 ELSE 1 END, p.created_at ASC LIMIT 1) m_plant,
 (SELECT DATE(p.created_at) FROM predictions p WHERE p.cycle_id=c.id
   ORDER BY CASE WHEN p.model_id LIKE '%plant_plus_w%' THEN 0 ELSE 1 END, p.created_at ASC LIMIT 1) at_plant,
 (SELECT p.pred_days FROM predictions p WHERE p.cycle_id=c.id ORDER BY p.created_at DESC LIMIT 1) pd_latest,
 (SELECT COALESCE(p.postproc_total_kg,p.pred_total_kg) FROM predictions p WHERE p.cycle_id=c.id ORDER BY p.created_at DESC LIMIT 1) kg_latest
FROM cycles c JOIN beds b ON b.id=c.bed_id
WHERE b.active=1 AND (c.harvest_end IS NULL OR c.harvest_end >= '2026-05-01')
ORDER BY b.name, c.plant_date");
$beds = [];
$all = [];
while ($r = mysqli_fetch_assoc($res)) {
    $r['pd_plant'] = $r['pd_plant'] !== null ? (float)$r['pd_plant'] : null;
    $beds[$r['bed']][] = $r;
    $all[(int)$r['id']] = $r;
}
// harvest rows per cycle (non-gomi)
$hv = [];
$res = mysqli_query($link, "SELECT h.cycle_id, h.harvest_date, h.harvest_kg, lt.name lt FROM harvests h LEFT JOIN loss_types lt ON lt.id=h.loss_type_id WHERE h.harvest_date >= '2026-05-01'");
while ($r = mysqli_fetch_assoc($res)) {
    if (in_array($r['lt'], $GOMI, true)) continue;
    $hv[(int)$r['cycle_id']][] = [$r['harvest_date'], (float)$r['harvest_kg']];
}
$ship = [];
$res = mysqli_query($link, "SELECT week_start_date w, committed_amount_kg kg FROM calendar_shipments WHERE source='gcal' ORDER BY id");
while ($r = mysqli_fetch_assoc($res)) { if (!isset($ship[$r['w']])) $ship[$r['w']] = (float)$r['kg']; }

// ---- pd curve: plant-time pd by plant date (median within ±4d) ----
$pts = [];
foreach ($all as $c) { if ($c['pd_plant'] !== null && $c['plant_date']) $pts[] = [$c['plant_date'], $c['pd_plant']]; }
function pd_at(string $d, array $pts): float {
    $near = [];
    foreach ($pts as [$pd, $v]) { if (abs(d_diff($pd, $d)) <= 4) $near[] = $v; }
    if (!$near) {
        usort($pts, fn($a, $b) => abs(d_diff($a[0], $d)) <=> abs(d_diff($b[0], $d)));
        $near = [$pts[0][1]];
    }
    sort($near);
    return $near[intdiv(count($near), 2)];
}

echo "today=$today curW=$curW\n";
echo "\n=== plant-time pd by plant date (Jul-Sep) + model/created ===\n";
$tmp = $all;
usort($tmp, fn($a, $b) => strcmp((string)$a['plant_date'], (string)$b['plant_date']));
foreach ($tmp as $c) {
    if ($c['plant_date'] < '2026-07-01' || $c['plant_date'] > '2026-09-05') continue;
    $real = $c['harvest_start'] ? d_diff($c['harvest_start'], $c['plant_date']) : null;
    echo sprintf("%s %-6s c%-4d pdP=%5.1f pdL=%5s realStart=%s model=%s at=%s\n", $c['plant_date'], $c['bed'], $c['id'],
        (float)$c['pd_plant'], $c['pd_latest'] === null ? '-' : round((float)$c['pd_latest'], 1), $real ?? 'OPEN', $c['m_plant'], $c['at_plant']);
}

/**
 * シナリオでベッドの連鎖を再生し、週供給 supply[w] を返す
 * $capGap: 空き日数上限(null=実績)  $cutX: 予測+X日で打ち切り(null=実績)
 */
function run_scenario(array $beds, array $hv, array $pts, string $today, ?int $capGap, ?int $cutX, float $newKg, array &$log): array
{
    $supply = [];
    $add = function (string $d, float $kg) use (&$supply, $today) {
        $w = $d < $today ? wk($d) : wk($d);
        $supply[$w] = ($supply[$w] ?? 0) + $kg;
    };
    $curW = wk($today);
    foreach ($beds as $bed => $cs) {
        $prevEnd = null;       // シナリオ上の前作終了日
        $prevActEnd = null;    // 実績の前作終了日
        $n = count($cs);
        foreach ($cs as $i => $c) {
            $actPlant = $c['plant_date'];
            if (!$actPlant) continue;
            $actGap = $prevActEnd ? d_diff($actPlant, $prevActEnd) : null;
            if ($prevEnd === null) {
                $plant = $actPlant;
            } else {
                $gap = $actGap === null ? 0 : max(0, $actGap);
                if ($capGap !== null) $gap = min($gap, $capGap);
                $plant = d_add($prevEnd, $gap);
                // 前作が早まった分だけ早まる（実績より遅くはしない）
                if ($plant > $actPlant && $capGap === null && $cutX === null) $plant = $actPlant;
            }
            $shift = d_diff($plant, $actPlant);
            $pdAct = $c['pd_plant'];
            $pd = ($shift === 0 && $pdAct !== null) ? $pdAct : pd_at($plant, $pts);
            $exp = d_add($plant, (int)round($pd));
            $done = $c['harvest_end'] !== null;
            $actEnd = $c['harvest_end'];

            if ($done) {
                $realDur = d_diff($actEnd, $actPlant);
                $end = d_add($plant, $realDur);
                $cut = false;
                if ($cutX !== null && $pdAct !== null && $end > d_add($exp, $cutX)) {
                    $end = d_add($exp, $cutX);
                    $cut = true;
                }
                if ($end > $today) { $end = $today; }
                // 収穫kgは実績日を shift して計上。打ち切り後の収穫は廃棄
                foreach ($hv[(int)$c['id']] ?? [] as [$hd, $kg]) {
                    $nd = d_add($hd, $shift);
                    if ($cut && $nd > $end) continue;
                    if ($nd > $today) $nd = $today;
                    $add($nd, $kg);
                }
                if ($cut) $log[] = "$bed c{$c['id']} cut end=$end (act $actEnd)";
                $prevEnd = $end;
                $prevActEnd = $actEnd;
                if ($i === $n - 1) {
                    // 実績では空きベッドのまま → シナリオで次作を置く
                    $np = d_add($end, $capGap ?? d_diff($today, $actEnd) + 999);
                    if ($capGap !== null || $cut) {
                        $g = $capGap ?? $GLOBALS['GAP'];
                        $np = d_add($end, $g);
                        if ($np <= $today) {
                            $ne = d_add($np, (int)round(pd_at($np, $pts)));
                            $add($ne < $today ? $today : $ne, $newKg);
                            $log[] = "$bed NEW plant=$np exp=$ne";
                        }
                    }
                }
            } else {
                // 未完了: 残kgを予測週へ。打ち切りなら廃棄して次作
                $remain = max(0.0, (float)$c['kg_latest'] - array_sum(array_column($hv[(int)$c['id']] ?? [], 1)));
                foreach ($hv[(int)$c['id']] ?? [] as [$hd, $kg]) { $add(d_add($hd, $shift), $kg); }
                if ($cutX !== null && d_add($exp, $cutX) < $today) {
                    $end = d_add($exp, $cutX);
                    $np = d_add($end, $capGap ?? $GLOBALS['GAP']);
                    $ne = d_add($np, (int)round(pd_at($np, $pts)));
                    $add($ne < $today ? $today : $ne, $newKg);
                    $log[] = "$bed c{$c['id']} OPEN cut end=$end lose={$remain} NEW plant=$np exp=$ne";
                } else {
                    $add($exp < $today ? $today : $exp, $remain);
                    if ($shift !== 0) $log[] = "$bed c{$c['id']} plant {$actPlant}->{$plant} exp=$exp";
                }
            }
        }
    }
    ksort($supply);
    return $supply;
}

function balance(array $supply, array $ship, string $from, string $to): array
{
    $rows = [];
    $bal = 0.0;
    $first = null;
    for ($w = $from; $w <= $to; $w = d_add($w, 7)) {
        $s = $supply[$w] ?? 0.0;
        $o = $ship[$w] ?? 0.0;
        $bal += $s - $o;
        if ($first === null && $bal < 0) $first = $w;
        $rows[$w] = [$s, $o, $bal];
    }
    return [$rows, $first];
}

$scen = [
    'S0 実績' => [null, null],
    'S1 ①空き≤5日' => [$GAP, null],
    'S2a ②予測+0日で打切' => [null, 0],
    'S2b ②予測+7日で打切' => [null, 7],
    'S2c ②予測+14日で打切' => [null, 14],
    'S3 ①+②(+7)' => [$GAP, 7],
    'S4 ①+②(+14)' => [$GAP, 14],
];
$results = [];
foreach ($scen as $name => [$cap, $cut]) {
    $log = [];
    $sup = run_scenario($beds, $hv, $pts, $today, $cap, $cut, $NEW_KG, $log);
    [$rows, $first] = balance($sup, $ship, $shipStart, $horizon);
    $results[$name] = [$rows, $first, $log, $sup];
}

echo "\n=== weekly supply / balance by scenario (from $shipStart) ===\n";
echo str_pad('week', 11) . str_pad('ship', 6);
foreach ($results as $n => $_) echo ' | ' . str_pad(mb_substr($n, 0, 14), 16);
echo "\n";
for ($w = $shipStart; $w <= $horizon; $w = d_add($w, 7)) {
    echo $w . ' ' . str_pad((string)round($ship[$w] ?? 0), 5);
    foreach ($results as $n => [$rows]) {
        [$s, , $b] = $rows[$w];
        echo ' | ' . str_pad(sprintf('%5.0f %6.0f', $s, $b), 16);
    }
    echo "\n";
}
echo "\n=== first stockout week (balance<0) / pre-ship harvest kg (before $shipStart) ===\n";
foreach ($results as $n => [$rows, $first, $log, $sup]) {
    $pre = 0.0;
    foreach ($sup as $w => $kg) { if ($w < $shipStart && $w >= '2026-07-01') $pre += $kg; }
    $min = min(array_column($rows, 2));
    echo sprintf("%-22s first=%s minBal=%6.0f preShipHarvest(7/1-)=%6.0f\n", $n, $first ?? 'none', $min, $pre);
}
foreach (['S1 ①空き≤5日', 'S2b ②予測+7日で打切', 'S3 ①+②(+7)'] as $n) {
    echo "\n--- log $n ---\n" . implode("\n", $results[$n][2]) . "\n";
}

echo "\n=== canonical inventory rows (forecast page) ===\n";
foreach (supply_inventory_surplus_rows($link) as $r) {
    if ($r['week_start_date'] > '2026-11-29') break;
    echo sprintf("%s fc=%6.0f ship=%5s surplus=%6.0f%s\n", $r['week_start_date'], $r['forecast_kg'],
        $r['ship_kg'] === null ? '-' : round($r['ship_kg']), $r['surplus_kg'], $r['is_elapsed'] ? ' (past)' : '');
}
