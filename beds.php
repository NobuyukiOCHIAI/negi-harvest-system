<?php
/**
 * ベッドマネジメント — 稼働 / 非稼働
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/nav.php';
require_once __DIR__ . '/lib/beds.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$flash = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'set') {
            $bedId = (int)($_POST['bed_id'] ?? 0);
            $active = ((int)($_POST['active'] ?? 0)) === 1;
            $r = bed_set_active($link, $bedId, $active);
            $row = bed_fetch($link, $bedId);
            $name = $row['name'] ?? ('#' . $bedId);
            if ($active) {
                $flash = $name . ' を稼働にしました。';
            } else {
                $flash = $name . ' を非稼働にしました。過去データは閲覧できます。';
                if ($r['skipped'] > 0) {
                    $flash .= ' 未実施の定植計画を ' . $r['skipped'] . ' 件スキップしました。';
                }
            }
        }
    } catch (Throwable $e) {
        $flashType = 'danger';
        $flash = $e->getMessage();
    }
}

$beds = [];
$res = mysqli_query(
    $link,
    "SELECT b.id, b.name, b.group_type, b.active,
            (SELECT c.id FROM cycles c WHERE c.bed_id = b.id AND c.harvest_end IS NULL LIMIT 1) AS open_cycle_id
     FROM beds b
     ORDER BY b.group_type ASC, b.name ASC"
);
while ($row = mysqli_fetch_assoc($res)) {
    $beds[] = $row;
}
mysqli_free_result($res);

$groups = [];
foreach ($beds as $b) {
    $g = $b['group_type'] ?: 'その他';
    $groups[$g][] = $b;
}
$inactiveN = count(array_filter($beds, static fn($b) => (int)$b['active'] !== 1));
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#1b7a4a">
  <title>ベッドマネジメント</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="css/mobile-ui.css?v=20260814d">
</head>
<body>
<div class="container py-3">
  <div class="gf-header">
    <div>
      <h1 class="page-title">ベッドマネジメント</h1>
      <p class="page-sub">稼働 / 非稼働 · 非稼働 <?= (int)$inactiveN ?> ベッド</p>
    </div>
    <a class="btn btn-outline-success" href="settings.php">設定へ</a>
  </div>

  <div class="job-card mb-3">
    <div class="job-meta">
      非稼働にすると、過去サイクルの閲覧はできます。定植・収穫の登録はできず、今日の作業・モニター・予測・過栽培アラート・定植計画からも外れます。
    </div>
  </div>

  <?php if ($flash !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php foreach ($groups as $gName => $list): ?>
    <h2 class="section-title"><?= gf_icon('bed') ?> <?= htmlspecialchars($gName, ENT_QUOTES, 'UTF-8') ?></h2>
    <?php foreach ($list as $b):
      $on = (int)$b['active'] === 1;
      $busy = !empty($b['open_cycle_id']);
      ?>
      <div class="bed-mgmt <?= $on ? '' : 'inactive' ?>">
        <div>
          <div class="bm-name"><?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?></div>
          <div class="bm-meta">
            <?php if ($on): ?>
              <span class="badge-status growing">稼働</span>
            <?php else: ?>
              <span class="badge-status empty">非稼働</span>
            <?php endif; ?>
            <?php if ($busy): ?>
              <a href="bed_cycles.php?bed_id=<?= (int)$b['id'] ?>">栽培中</a>
            <?php else: ?>
              <a href="bed_cycles.php?bed_id=<?= (int)$b['id'] ?>">履歴</a>
            <?php endif; ?>
          </div>
        </div>
        <form method="post">
          <input type="hidden" name="action" value="set">
          <input type="hidden" name="bed_id" value="<?= (int)$b['id'] ?>">
          <input type="hidden" name="active" value="<?= $on ? 0 : 1 ?>">
          <button type="submit" class="btn <?= $on ? 'btn-outline-secondary' : 'btn-success' ?>"
            <?= ($on && $busy) ? 'disabled' : '' ?>
            <?= ($on && $busy) ? 'title="栽培サイクルが途中のため非稼働にできません"' : '' ?>>
            <?= $on ? '非稼働' : '稼働にする' ?>
          </button>
        </form>
      </div>
    <?php endforeach; ?>
  <?php endforeach; ?>
</div>
<?php forecast_nav('settings'); ?>
</body>
</html>
