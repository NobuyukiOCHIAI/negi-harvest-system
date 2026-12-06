<?php
/**
 * 収穫入力 — 簡易入力 + 直近サイクル訂正
 */
require_once '../db.php';
require_once __DIR__ . '/../lib/build_features.php';
require_once __DIR__ . '/../lib/predict_ridge.php';
require_once __DIR__ . '/../lib/cycle_state.php';
require_once __DIR__ . '/../api/logging.php';
require_once __DIR__ . '/../lib/beds.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$selected_user_id = $_COOKIE['gf_fc_useit_id'] ?? '';
$message = null;
$messageType = 'success';
$preCycleId = (int)($_GET['cycle_id'] ?? 0);
$editHarvestId = (int)($_GET['edit'] ?? 0);
$preBedId = 0;

/**
 * @return int|null GOMI loss_type id
 */
function harvest_gomi_loss_type_id(mysqli $link): ?int
{
    $res = mysqli_query(
        $link,
        "SELECT id FROM loss_types WHERE name IN ('GOMI','ゴミ','gomi') ORDER BY id ASC LIMIT 1"
    );
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if ($res) {
        mysqli_free_result($res);
    }
    return $row ? (int)$row['id'] : null;
}

/**
 * 登録直後の緑帯。載った中身だけ。評価文言は付けない。
 */
function harvest_landed_line(
    mysqli $link,
    int $bedId,
    string $date,
    float $kg,
    string $token,
    array $state,
    bool $gomi
): string {
    $name = '';
    $st = mysqli_prepare($link, 'SELECT name FROM beds WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($st, 'i', $bedId);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    if ($row = mysqli_fetch_assoc($res)) {
        $name = (string)$row['name'];
    }
    mysqli_stmt_close($st);

    $kgText = rtrim(rtrim(number_format($kg, 1, '.', ''), '0'), '.');
    if ($token === 'rest') {
        $thisLabel = '残りを全て';
    } elseif ($token === 'all' || $token === '1' || $token === '1.0') {
        $thisLabel = '全体';
    } else {
        $thisLabel = harvest_ratio_token_to_label($token);
    }
    $sumLabel = harvest_ratio_sum_label((float)($state['ratio_sum'] ?? 0));
    $bits = [$name, substr($date, 0, 10), $kgText . 'kg', '今回' . $thisLabel, '累積' . $sumLabel];
    $line = implode(' · ', array_values(array_filter($bits, static function ($v) {
        return $v !== '' && $v !== 'kg';
    })));
    if ($gomi) {
        $line .= ' · ゴミ';
    }
    return $line;
}

$gomiLossId = harvest_gomi_loss_type_id($link);

$editRow = null;
if ($editHarvestId > 0) {
    $st = mysqli_prepare(
        $link,
        "SELECT h.*, c.bed_id, c.harvest_end, b.name AS bed_name
         FROM harvests h
         JOIN cycles c ON c.id = h.cycle_id
         JOIN beds b ON b.id = c.bed_id
         WHERE h.id = ? LIMIT 1"
    );
    mysqli_stmt_bind_param($st, 'i', $editHarvestId);
    mysqli_stmt_execute($st);
    $rr = mysqli_stmt_get_result($st);
    $editRow = mysqli_fetch_assoc($rr) ?: null;
    mysqli_stmt_close($st);
    if ($editRow) {
        $preCycleId = (int)$editRow['cycle_id'];
        $preBedId = (int)$editRow['bed_id'];
    }
}

if ($preCycleId > 0 && $preBedId <= 0) {
    $st = mysqli_prepare($link, 'SELECT bed_id FROM cycles WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($st, 'i', $preCycleId);
    mysqli_stmt_execute($st);
    $rr = mysqli_stmt_get_result($st);
    if ($row = mysqli_fetch_assoc($rr)) {
        $preBedId = (int)$row['bed_id'];
    }
    mysqli_stmt_close($st);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'create';
    $cycleId = (int)($_POST['cycle_id'] ?? 0);
    $bedId = (int)($_POST['bed_id'] ?? 0);
    $harvestDate = $_POST['harvest_date'] ?? '';
    $harvestKg = (float)($_POST['harvest_kg'] ?? 0);
    $ratioToken = trim((string)($_POST['harvest_ratio'] ?? ''));
    $userId = (int)($_POST['user_id'] ?? 0);
    $sizeEval = $_POST['size_eval'] ?? 'normal';
    $note = $_POST['note'] ?? '';
    $lossChoice = $_POST['loss_choice'] ?? 'none'; // none | gomi
    $harvestId = (int)($_POST['harvest_id'] ?? 0);

    if ($sizeEval === '') {
        $sizeEval = 'normal';
    }

    $lossTypeId = null;
    if ($lossChoice === 'gomi') {
        if ($gomiLossId === null) {
            $messageType = 'danger';
            $message = 'ゴミ区分（loss_types）が未登録です。';
        } else {
            $lossTypeId = $gomiLossId;
        }
    }

    try {
        if ($messageType === 'danger' && $message) {
            throw new RuntimeException($message);
        }
        if ($cycleId <= 0 || $bedId <= 0 || $harvestDate === '' || $harvestKg <= 0 || $ratioToken === '' || $userId <= 0) {
            throw new InvalidArgumentException('必須項目が不足しています。');
        }
        if (!in_array($sizeEval, ['big', 'normal', 'small'], true)) {
            throw new InvalidArgumentException('状態の値が不正です。');
        }
        if (!in_array($lossChoice, ['none', 'gomi'], true)) {
            throw new InvalidArgumentException('廃棄区分が不正です。');
        }
        if ($action !== 'update') {
            bed_assert_active($link, $bedId, '収穫');
        }

        mysqli_begin_transaction($link);

        if ($action === 'update') {
            if ($harvestId <= 0) {
                throw new InvalidArgumentException('訂正対象がありません。');
            }
            $stmt = mysqli_prepare(
                $link,
                "SELECT h.*, c.bed_id, c.harvest_end
                 FROM harvests h
                 JOIN cycles c ON c.id = h.cycle_id
                 WHERE h.id = ? FOR UPDATE"
            );
            mysqli_stmt_bind_param($stmt, 'i', $harvestId);
            mysqli_stmt_execute($stmt);
            $ores = mysqli_stmt_get_result($stmt);
            $old = mysqli_fetch_assoc($ores);
            mysqli_stmt_close($stmt);
            if (!$old) {
                throw new RuntimeException('訂正対象の収穫が見つかりません。');
            }
            $cycleId = (int)$old['cycle_id'];
            $bedId = (int)$old['bed_id'];
            bed_assert_active($link, $bedId, '収穫訂正');

            $already = harvest_ratio_cycle_sum($link, $cycleId, $harvestId);
            $harvestRatio = harvest_ratio_resolve_token($ratioToken, $already);
            if ($harvestRatio === null) {
                throw new InvalidArgumentException('収穫面積比が不正か、残り面積を超えています。');
            }

            if ($lossTypeId === null) {
                $stmt = mysqli_prepare(
                    $link,
                    "UPDATE harvests
                     SET harvest_date=?, harvest_kg=?, loss_type_id=NULL, user_id=?,
                         harvest_ratio=?, size_eval=?, note=?
                     WHERE id=?"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    'sdidssi',
                    $harvestDate,
                    $harvestKg,
                    $userId,
                    $harvestRatio,
                    $sizeEval,
                    $note,
                    $harvestId
                );
            } else {
                $stmt = mysqli_prepare(
                    $link,
                    "UPDATE harvests
                     SET harvest_date=?, harvest_kg=?, loss_type_id=?, user_id=?,
                         harvest_ratio=?, size_eval=?, note=?
                     WHERE id=?"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    'sdiidssi',
                    $harvestDate,
                    $harvestKg,
                    $lossTypeId,
                    $userId,
                    $harvestRatio,
                    $sizeEval,
                    $note,
                    $harvestId
                );
            }
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // 集荷の粗い同期: 旧日付・旧量を消し、非ゴミなら新値を入れる
            $oldDate = $old['harvest_date'];
            $oldKg = (float)$old['harvest_kg'];
            $stmt = mysqli_prepare(
                $link,
                "DELETE FROM collections
                 WHERE cycle_id=? AND pickup_date=? AND ABS(amount_kg - ?) < 0.05
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmt, 'isd', $cycleId, $oldDate, $oldKg);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            if ($lossChoice !== 'gomi') {
                $stmt = mysqli_prepare(
                    $link,
                    'INSERT INTO collections (cycle_id, pickup_date, amount_kg) VALUES (?, ?, ?)'
                );
                mysqli_stmt_bind_param($stmt, 'isd', $cycleId, $harvestDate, $harvestKg);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }

            $state = refresh_cycle_harvest_state($link, $cycleId);
            try {
                rebuild_and_predict_cycle($link, $cycleId, true, 'mid');
            } catch (Throwable $e) {
                log_error('harvest update predict failed', [
                    'cycle_id' => $cycleId,
                    'error' => $e->getMessage(),
                ]);
            }
            mysqli_commit($link);
            setcookie('gf_fc_useit_id', (string)$userId, time() + (60 * 60 * 24 * 14), '/');
            $selected_user_id = (string)$userId;
            $message = '収穫を訂正しました。' . harvest_landed_line(
                $link,
                $bedId,
                $harvestDate,
                $harvestKg,
                $ratioToken,
                $state,
                $lossChoice === 'gomi'
            );
            $editHarvestId = 0;
            $editRow = null;
        } else {
            // create
            $stmt = mysqli_prepare(
                $link,
                'SELECT id, bed_id, harvest_end FROM cycles WHERE id = ? FOR UPDATE'
            );
            mysqli_stmt_bind_param($stmt, 'i', $cycleId);
            mysqli_stmt_execute($stmt);
            $cres = mysqli_stmt_get_result($stmt);
            $cycle = mysqli_fetch_assoc($cres);
            mysqli_stmt_close($stmt);

            if (!$cycle || (int)$cycle['bed_id'] !== $bedId) {
                throw new RuntimeException('サイクルが見つからないか、ベッドと一致しません。');
            }
            if ($cycle['harvest_end'] !== null) {
                throw new RuntimeException('このサイクルは収穫完了済みです。新しい定植を登録してください。');
            }

            $already = harvest_ratio_cycle_sum($link, $cycleId, 0);
            $harvestRatio = harvest_ratio_resolve_token($ratioToken, $already);
            if ($harvestRatio === null) {
                throw new InvalidArgumentException('収穫面積比が不正か、残り面積を超えています。');
            }

            if ($lossTypeId === null) {
                $stmt = mysqli_prepare(
                    $link,
                    "INSERT INTO harvests
                      (cycle_id, harvest_date, harvest_kg, loss_type_id, user_id, harvest_ratio, size_eval, note)
                     VALUES (?, ?, ?, NULL, ?, ?, ?, ?)"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    'isdidss',
                    $cycleId,
                    $harvestDate,
                    $harvestKg,
                    $userId,
                    $harvestRatio,
                    $sizeEval,
                    $note
                );
            } else {
                $stmt = mysqli_prepare(
                    $link,
                    "INSERT INTO harvests
                      (cycle_id, harvest_date, harvest_kg, loss_type_id, user_id, harvest_ratio, size_eval, note)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    'isdiidss',
                    $cycleId,
                    $harvestDate,
                    $harvestKg,
                    $lossTypeId,
                    $userId,
                    $harvestRatio,
                    $sizeEval,
                    $note
                );
            }
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            if ($lossChoice !== 'gomi') {
                $stmt = mysqli_prepare(
                    $link,
                    'INSERT INTO collections (cycle_id, pickup_date, amount_kg) VALUES (?, ?, ?)'
                );
                mysqli_stmt_bind_param($stmt, 'isd', $cycleId, $harvestDate, $harvestKg);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
            }

            $state = refresh_cycle_harvest_state($link, $cycleId);
            try {
                rebuild_and_predict_cycle($link, $cycleId, true, 'mid');
            } catch (Throwable $e) {
                log_error('harvest predict failed', [
                    'cycle_id' => $cycleId,
                    'error' => $e->getMessage(),
                ]);
            }
            mysqli_commit($link);
            setcookie('gf_fc_useit_id', (string)$userId, time() + (60 * 60 * 24 * 14), '/');
            $selected_user_id = (string)$userId;
            $landed = harvest_landed_line(
                $link,
                $bedId,
                $harvestDate,
                $harvestKg,
                $ratioToken,
                $state,
                $lossChoice === 'gomi'
            );
            if ($state['status'] === 'closed') {
                require_once __DIR__ . '/../lib/supply_ops.php';
                $ens = supply_ensure_full_rotation($link, true);
                $message = '収穫を登録し、サイクルを完了しました。' . $landed
                    . ($ens['created'] > 0 ? ' · 空きベッドへ常時回転を自動投入' : '');
            } else {
                $message = '途中収穫を登録しました。' . $landed;
            }
        }
    } catch (Throwable $e) {
        if (isset($link) && $link instanceof mysqli) {
            @mysqli_rollback($link);
        }
        $messageType = 'danger';
        $message = ($action === 'update' ? '訂正に失敗しました: ' : '登録に失敗しました: ') . $e->getMessage();
        log_error('harvest failed', ['error' => $e->getMessage(), 'action' => $action]);
    }
}

$isEdit = ($editRow !== null);
$formSize = $isEdit ? (string)($editRow['size_eval'] ?: 'normal') : 'normal';
$formLossGomi = $isEdit && $gomiLossId !== null && (int)($editRow['loss_type_id'] ?? 0) === $gomiLossId;
$formRatio = $isEdit ? (float)$editRow['harvest_ratio'] : null;
$formDate = $isEdit ? (string)$editRow['harvest_date'] : '';
$formKg = $isEdit ? (string)$editRow['harvest_kg'] : '';
$formNote = $isEdit ? (string)($editRow['note'] ?? '') : '';
$editAlready = 0.0;
if ($isEdit && $preCycleId > 0) {
    $editAlready = harvest_ratio_cycle_sum($link, $preCycleId, $editHarvestId);
}
$initialRemaining = $isEdit ? max(0.0, harvest_ratio_round(1.0 - $editAlready)) : 1.0;
$initialContinuation = $isEdit && $editAlready > 1e-6;
$initialChoices = harvest_ratio_choice_list($initialRemaining, $initialContinuation);
$initialToken = $isEdit && $formRatio !== null ? harvest_ratio_token_from_value($formRatio) : '';
$blockInactive = ($preBedId > 0 && !bed_is_active($link, $preBedId));
if ($blockInactive && $message === null) {
    $messageType = 'warning';
    $message = 'このベッドは非稼働のため収穫登録できません。履歴はベッドのサイクル画面で閲覧できます。';
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="UTF-8">
  <title><?= $isEdit ? '収穫訂正' : '収穫入力' ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#1b7a4a">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="../css/mobile-ui.css?v=20260923b">
</head>
<body class="field-entry">
<div class="container py-3">
  <div class="gf-header">
    <div>
      <h1 class="page-title"><?= $isEdit ? '収穫訂正' : '収穫入力' ?></h1>
      <p class="page-sub">ベッドを選んで、量と面積比を登録</p>
    </div>
    <a class="btn btn-outline-success" href="../today.php">今日の作業へ</a>
  </div>
  <?php if ($message): ?>
    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
  <?php endif; ?>

  <?php if ($blockInactive): ?>
    <a class="btn btn-outline-success btn-lg w-100" href="../bed_cycles.php?bed_id=<?= (int)$preBedId ?>">サイクル履歴を見る</a>
  <?php else: ?>

  <?php if ($isEdit): ?>
    <div class="alert alert-warning py-2">
      <table class="kv mb-0">
        <tr>
          <th>訂正</th>
          <td><?= htmlspecialchars($editRow['bed_name'], ENT_QUOTES, 'UTF-8') ?> · 収穫#<?= (int)$editRow['id'] ?></td>
        </tr>
      </table>
      <a href="harvest.php">新規入力に戻る</a>
    </div>
  <?php endif; ?>

  <form method="POST" id="harvest_form">
    <input type="hidden" name="action" value="<?= $isEdit ? 'update' : 'create' ?>">
    <?php if ($isEdit): ?>
      <input type="hidden" name="harvest_id" value="<?= (int)$editRow['id'] ?>">
    <?php endif; ?>

    <div class="mb-4">
      <label for="user_id" class="form-label">登録者（担当）</label>
      <select class="form-select form-select-lg" name="user_id" id="user_id" required onchange="saveUserCookie()">
        <option value="">選択してください</option>
        <?php
        $res = mysqli_query($link, 'SELECT id, name FROM users WHERE active=1 ORDER BY name');
        while ($u = mysqli_fetch_assoc($res)) {
            $sel = ((string)$u['id'] === (string)$selected_user_id) ? 'selected' : '';
            echo '<option value="' . (int)$u['id'] . '" ' . $sel . '>' . htmlspecialchars($u['name']) . '</option>';
        }
        ?>
      </select>
    </div>

    <div class="mb-3">
      <label for="bed" class="form-label">ベッド名</label>
      <select id="bed" name="bed_id" class="form-select form-select-lg" required>
        <option value="">選択してください</option>
        <?php
        $res = mysqli_query($link, 'SELECT id, name FROM beds WHERE active=1 ORDER BY name');
        while ($b = mysqli_fetch_assoc($res)) {
            $sel = ($preBedId > 0 && (int)$b['id'] === $preBedId) ? ' selected' : '';
            echo '<option value="' . (int)$b['id'] . '"' . $sel . '>' . htmlspecialchars($b['name']) . '</option>';
        }
        ?>
      </select>
    </div>

    <div id="recent_cycles_wrap" class="mb-4">
      <h2 class="section-title">直近のサイクル</h2>
      <div id="recent_cycles">ベッドを選択すると、そのベッドの直近サイクルを表示します。</div>
    </div>

    <div class="mb-4">
      <label for="harvest_date" class="form-label">収穫日</label>
      <input type="date" id="harvest_date" name="harvest_date" class="form-control form-control-lg" required
        value="<?= htmlspecialchars($formDate, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div class="mb-4">
      <label class="form-label">今回の収穫面積比</label>
      <div id="ratio_group" class="field-choice" role="group">
        <?php
        $i = 0;
        foreach ($initialChoices as $ch):
            $i++;
            $val = (string)$ch['value'];
            $lab = (string)$ch['label'];
            $checked = ($initialToken !== '' && $initialToken === $val) ? ' checked' : '';
            $req = ($i === 1) ? ' required' : '';
            $btnClass = ($val === 'all' || $val === 'rest') ? 'primary' : 'secondary';
        ?>
          <input type="radio" class="btn-check" name="harvest_ratio" id="r<?= $i ?>" value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>"<?= $checked ?><?= $req ?>>
          <label class="btn btn-outline-<?= $btnClass ?>" for="r<?= $i ?>"><?= htmlspecialchars($lab, ENT_QUOTES, 'UTF-8') ?></label>
        <?php endforeach; ?>
      </div>
      <div id="ratio_help" class="form-text">途中収穫があるときは、残り面積以下だけ選べます。最後は「残りを全て」で完了します。</div>
    </div>

    <div class="mb-4">
      <label for="harvest_kg" class="form-label">収穫量（kg）</label>
      <input id="harvest_kg" type="number" step="0.1" min="0.1" class="form-control form-control-lg" name="harvest_kg" required
        value="<?= htmlspecialchars($formKg, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div class="mb-4">
      <label class="form-label">状態</label>
      <div class="field-choice cols-3" role="group">
        <input type="radio" class="btn-check" name="size_eval" id="s1" value="big"<?= $formSize === 'big' ? ' checked' : '' ?>>
        <label class="btn btn-outline-secondary" for="s1">大きめ</label>
        <input type="radio" class="btn-check" name="size_eval" id="s2" value="normal"<?= $formSize === 'normal' ? ' checked' : '' ?> required>
        <label class="btn btn-outline-primary" for="s2">適当</label>
        <input type="radio" class="btn-check" name="size_eval" id="s3" value="small"<?= $formSize === 'small' ? ' checked' : '' ?>>
        <label class="btn btn-outline-secondary" for="s3">小さめ</label>
      </div>
      <div class="form-text">通常は「適当」のままでOKです。</div>
    </div>

    <div class="mb-4">
      <label class="form-label">廃棄・ゴミ区分</label>
      <div class="field-choice" role="group">
        <input type="radio" class="btn-check" name="loss_choice" id="loss_none" value="none"<?= !$formLossGomi ? ' checked' : '' ?> required>
        <label class="btn btn-outline-primary" for="loss_none">なし</label>
        <input type="radio" class="btn-check" name="loss_choice" id="loss_gomi" value="gomi"<?= $formLossGomi ? ' checked' : '' ?>
          <?= $gomiLossId === null ? ' disabled' : '' ?>>
        <label class="btn btn-outline-danger" for="loss_gomi">ゴミ</label>
      </div>
      <?php if ($gomiLossId === null): ?>
        <div class="form-text text-danger">loss_types にゴミが未登録のため「ゴミ」は選べません。</div>
      <?php else: ?>
        <div class="form-text">デフォルトは「なし」。ゴミのときだけ出荷（集荷）に載せません。</div>
      <?php endif; ?>
    </div>

    <div class="mb-4">
      <label for="note" class="form-label">備考</label>
      <textarea id="note" class="form-control" name="note" rows="2"><?= htmlspecialchars($formNote, ENT_QUOTES, 'UTF-8') ?></textarea>
    </div>

    <input type="hidden" name="cycle_id" id="cycle_id" value="<?= $preCycleId > 0 ? (int)$preCycleId : '' ?>">
    <div class="field-submit">
      <button type="submit" id="submit_btn" class="btn btn-primary btn-lg w-100" <?= ($preCycleId > 0 || $isEdit) ? '' : 'disabled' ?>>
        <?= $isEdit ? '訂正を保存' : '登録' ?>
      </button>
    </div>
  </form>
  <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../lib/nav.php';
forecast_nav('today', '../');
?>
<?php if (!$blockInactive): ?>
<script>
function saveUserCookie() {
  const userId = document.getElementById('user_id').value;
  if (!userId) return;
  const d = new Date();
  d.setTime(d.getTime() + (14*24*60*60*1000));
  document.cookie = "gf_fc_useit_id=" + userId + "; expires=" + d.toUTCString() + "; path=/";
}

function escapeHtml(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({
    '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
  }[c]));
}

function applyRatioChoices(choices, selected) {
  const box = document.getElementById('ratio_group');
  const help = document.getElementById('ratio_help');
  if (!box) return;
  const prev = selected || (box.querySelector('input[name="harvest_ratio"]:checked') || {}).value || '';
  box.className = 'field-choice';
  box.innerHTML = '';
  (choices || []).forEach((ch, i) => {
    const id = 'r' + (i + 1);
    const input = document.createElement('input');
    input.type = 'radio';
    input.className = 'btn-check';
    input.name = 'harvest_ratio';
    input.id = id;
    input.value = ch.value;
    if (i === 0) input.required = true;
    if (prev && prev === ch.value) input.checked = true;
    const lab = document.createElement('label');
    const emph = (ch.value === 'all' || ch.value === 'rest');
    lab.className = 'btn btn-outline-' + (emph ? 'primary' : 'secondary');
    lab.setAttribute('for', id);
    lab.textContent = ch.label;
    box.appendChild(input);
    box.appendChild(lab);
  });
  if (help) {
    const hasRest = (choices || []).some(ch => ch.value === 'rest');
    help.textContent = hasRest
      ? '残り面積以下の選択肢だけ表示しています。最後は「残りを全て」で完了します。'
      : '1回で全部取るときは「全体（完了）」。途中収穫のあとは残り面積以下だけ選べます。';
  }
}

function formatYmd(dateStr) {
  if (!dateStr) return '—';
  return String(dateStr).slice(0, 10);
}

function intKg(v) {
  const n = Math.round(Number(v));
  return Number.isFinite(n) ? String(n) : '—';
}

function statusHtml(status) {
  const icons = {
    closed: '<svg class="rc-status-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M8 12.5 11 15.5 16.5 9"/></svg>',
    growing: '<svg class="rc-status-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22V10"/><path d="M12 10c-4-2-6-5-6-8 4 0 6 2 6 5"/><path d="M12 10c4-2 6-5 6-8-4 0-6 2-6 5"/><path d="M7 22h10"/></svg>',
    harvesting: '<svg class="rc-status-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v10"/><path d="M8 8c0 4 1.5 7 4 9 2.5-2 4-5 4-9"/><path d="M5 21h14"/><path d="M9 21c0-2 1.5-3.5 3-3.5S15 19 15 21"/></svg>'
  };
  const labels = { harvesting: '収穫中', growing: '栽培中', closed: '完了' };
  const st = labels[status] ? status : 'closed';
  return '<span class="rc-status status-' + st + '">' + (icons[st] || '') + labels[st] + '</span>';
}

function ratioLabel(h) {
  if (h.ratio_label) return h.ratio_label;
  if (h.harvest_ratio != null) return Math.round(h.harvest_ratio * 100) + '%';
  return '—';
}

const harvestDateEl = document.getElementById('harvest_date');
if (!harvestDateEl.value) {
  harvestDateEl.valueAsDate = new Date();
}

function cycleCardHtml(c) {
  let html = '<div class="recent-cycle ' + (c.open ? 'open' : 'closed') + '" data-cycle-id="' + escapeHtml(c.cycle_id) + '">';
  html += '<div class="rc-head">' + statusHtml(c.status);
  html += '<span class="rc-id">#' + escapeHtml(c.cycle_id) + '</span></div>';
  html += '<table class="kv">';
  html += '<tr><th>播種</th><td>' + escapeHtml(formatYmd(c.sow_date)) + '</td></tr>';
  html += '<tr><th>定植</th><td>' + escapeHtml(formatYmd(c.plant_date)) + '</td></tr>';
  if (c.harvests && c.harvests.length) {
    html += '<tr><th>収穫量</th><td>' + escapeHtml(intKg(c.total_kg)) + 'kg</td></tr>';
  }
  html += '</table>';
  if (c.harvests && c.harvests.length) {
    html += '<div class="rc-harvests">';
    c.harvests.slice().reverse().slice(0, 6).forEach(h => {
      html += '<div class="rc-h">';
      html += '<div class="rc-h-main"><span>' + escapeHtml(formatYmd(h.harvest_date)) + '</span>';
      html += '<span>' + escapeHtml(intKg(h.harvest_kg)) + 'kg</span>';
      html += '<span class="rc-h-ratio">' + escapeHtml(ratioLabel(h)) + '</span>';
      html += '<a href="harvest.php?edit=' + encodeURIComponent(h.id) + '">訂正</a></div>';
      if (h.is_gomi) html += '<div class="rc-h-sub">ゴミ</div>';
      html += '</div>';
    });
    html += '</div>';
  }
  html += '</div>';
  return html;
}

function paintRecentCycles(box, cycles, hasMore, selectedId, scrollOlder) {
  box.className = 'recent-cycles-frame';
  let html = '';
  if (hasMore) {
    html += '<button type="button" class="btn btn-outline-secondary cycles-more" id="cycles_more">more</button>';
  }
  // 新しい順で受け取り、画面は古い方を上・栽培中を下（フォーム直上）にする。
  cycles.slice().reverse().forEach(c => { html += cycleCardHtml(c); });
  box.innerHTML = html;
  if (selectedId) {
    const sel = box.querySelector('.recent-cycle[data-cycle-id="' + selectedId + '"]');
    if (sel) sel.classList.add('selected');
  }
  const moreBtn = document.getElementById('cycles_more');
  if (moreBtn) {
    moreBtn.addEventListener('click', function () {
      loadOneOlderCycle();
    });
  }
  if (scrollOlder) {
    const anchor = moreBtn || box.querySelector('.recent-cycle');
    if (anchor) anchor.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}

let recentCycles = [];
let recentHasMore = false;
let recentLoading = false;
let recentBedId = '';

function fetchCyclePage(bedId, offset) {
  return fetch('get_bed_cycles.php?bed_id=' + encodeURIComponent(bedId) + '&offset=' + offset + '&limit=1')
    .then(r => r.json());
}

function loadOneOlderCycle() {
  const box = document.getElementById('recent_cycles');
  const cycleInput = document.getElementById('cycle_id');
  if (!recentBedId || !recentHasMore || recentLoading) return;
  recentLoading = true;
  const moreBtn = document.getElementById('cycles_more');
  if (moreBtn) {
    moreBtn.disabled = true;
    moreBtn.textContent = '…';
  }
  fetchCyclePage(recentBedId, recentCycles.length)
    .then(data => {
      const next = (data.cycles || [])[0];
      if (next) recentCycles.push(next);
      recentHasMore = !!(data.has_more && next);
      paintRecentCycles(box, recentCycles, recentHasMore, cycleInput.value, true);
    })
    .catch(() => {
      const moreBtn = document.getElementById('cycles_more');
      if (moreBtn) {
        moreBtn.disabled = false;
        moreBtn.textContent = 'more';
      }
    })
    .finally(() => { recentLoading = false; });
}

function loadCyclesForBed(bedId) {
  const box = document.getElementById('recent_cycles');
  const cycleInput = document.getElementById('cycle_id');
  const submitBtn = document.getElementById('submit_btn');
  const isEdit = <?= $isEdit ? 'true' : 'false' ?>;
  const preferCycle = <?= (int)$preCycleId ?>;

  recentCycles = [];
  recentHasMore = false;
  recentBedId = bedId ? String(bedId) : '';
  box.className = '';

  if (!isEdit) {
    cycleInput.value = '';
    submitBtn.disabled = true;
  }
  if (!bedId) {
    box.textContent = 'ベッドを選択すると、そのベッドの直近サイクルを表示します。';
    return;
  }
  box.innerHTML = '<div class="text-muted">読み込み中…</div>';

  fetchCyclePage(bedId, 0)
    .then(data => {
      const cycles = data.cycles || [];
      if (!cycles.length) {
        box.className = '';
        box.innerHTML = '<p class="text-danger mb-0">このベッドの直近サイクルがありません。先に定植を登録してください。</p>';
        return;
      }
      recentCycles = cycles.slice();
      recentHasMore = !!data.has_more;

      let autoCycle = null;
      cycles.forEach(c => {
        if (c.selectable && autoCycle === null) autoCycle = c.cycle_id;
        if (preferCycle && c.cycle_id === preferCycle) autoCycle = c.cycle_id;
      });

      if (!isEdit && autoCycle) {
        cycleInput.value = autoCycle;
        submitBtn.disabled = false;
      } else if (isEdit) {
        submitBtn.disabled = false;
        if (preferCycle) cycleInput.value = preferCycle;
      }

      paintRecentCycles(box, recentCycles, recentHasMore, cycleInput.value);

      const applyFor = cycles.find(c => String(c.cycle_id) === String(cycleInput.value))
        || cycles.find(c => c.selectable);
      if (applyFor && applyFor.ratio_choices && !isEdit) {
        applyRatioChoices(applyFor.ratio_choices);
      }
    })
    .catch(() => {
      box.className = '';
      box.innerHTML = '<p class="text-danger mb-0">サイクルの取得に失敗しました。</p>';
    });
}

document.getElementById('bed').addEventListener('change', function() {
  loadCyclesForBed(this.value);
});

<?php if ($preBedId > 0): ?>
document.getElementById('bed').dispatchEvent(new Event('change'));
<?php endif; ?>
</script>
<?php endif; ?>
</body>
</html>
