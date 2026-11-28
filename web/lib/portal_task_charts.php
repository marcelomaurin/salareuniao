<?php
declare(strict_types=1);

/*
 * Gráficos de Tarefas do Portal:
 * - Gráfico de Gantt (com ajuste de datas arrastando no cronograma)
 * - Diagrama de Rede (com criação/remoção de ligações entre tarefas)
 * - Gráfico de Recursos (carga de trabalho, alocação e custo por período)
 */

function portal_task_dates_norm(array $t): array {
    $today = date('Y-m-d');
    $created = !empty($t['created_at']) ? substr((string)$t['created_at'], 0, 10) : $today;
    $start = trim((string)($t['start_date'] ?? ''));
    $end = trim((string)($t['due_date'] ?? ''));
    if ($start === '' && $end === '') {
        $start = $created;
        $end = date('Y-m-d', strtotime($created . ' +3 days'));
    } elseif ($start === '') {
        $start = date('Y-m-d', strtotime($end . ' -3 days'));
    } elseif ($end === '') {
        $end = date('Y-m-d', strtotime($start . ' +3 days'));
    }
    if (strcmp($end, $start) < 0) {
        $end = $start;
    }
    $days = max(1, (int)round((strtotime($end) - strtotime($start)) / 86400) + 1);
    $prog = (int)($t['progress'] ?? 0);
    if (($t['status'] ?? '') === 'concluida' && $prog === 0) {
        $prog = 100;
    } elseif (($t['status'] ?? '') === 'em_andamento' && $prog === 0) {
        $prog = 50;
    }
    $prog = max(0, min(100, $prog));
    return [$start, $end, $days, $prog];
}

function portal_render_gantt(array $tasks, array $portal, string $csrf, bool $canEdit): void {
    if (!$tasks) {
        echo '<section class="pt-panel"><p class="pt-muted">Nenhuma tarefa encontrada para exibir no Gráfico de Gantt.</p></section>';
        return;
    }

    $norm = [];
    $minTs = PHP_INT_MAX;
    $maxTs = 0;
    foreach ($tasks as $t) {
        [$s, $e, $d, $p] = portal_task_dates_norm($t);
        $sTs = strtotime($s);
        $eTs = strtotime($e);
        if ($sTs < $minTs) $minTs = $sTs;
        if ($eTs > $maxTs) $maxTs = $eTs;
        $norm[(int)$t['id']] = ['task' => $t, 'start' => $s, 'end' => $e, 'days' => $d, 'progress' => $p];
    }
    // Margem de 2 dias antes e depois
    $minTs -= 2 * 86400;
    $maxTs += 3 * 86400;
    $totalDays = max(10, (int)round(($maxTs - $minTs) / 86400) + 1);
    $dayPx = 32;
    $chartW = $totalDays * $dayPx;
    $todayStr = date('Y-m-d');
    $todayOffset = (int)round((strtotime($todayStr) - $minTs) / 86400);
    ?>
    <section class="pt-panel">
      <div class="pt-panel-head" style="flex-wrap:wrap;gap:10px;">
        <div>
          <h2>📊 Gráfico de Gantt (Cronograma Interativo)</h2>
          <p class="pt-muted pt-small"><?= $canEdit ? 'Arraste a barra para mover as datas ou arraste as bordas esquerda/direita para alterar a duração.' : 'Visualização de início, fim, duração e progresso.' ?></p>
        </div>
        <span id="ganttSaveMsg" class="pt-small" style="color:#6ee7b7;"></span>
      </div>

      <div style="overflow-x:auto;border:1px solid var(--border-glass);border-radius:10px;background:rgba(0,0,0,0.18);">
        <div style="display:flex;min-width:<?= 260 + $chartW ?>px;">
          <!-- Coluna fixa de nomes -->
          <div style="width:260px;flex-shrink:0;border-right:1px solid var(--border-glass);">
            <div style="height:40px;padding:10px 12px;font-weight:700;font-size:0.8rem;border-bottom:1px solid var(--border-glass);color:var(--text-muted);">
              TAREFA / DURAÇÃO
            </div>
            <?php foreach ($norm as $tid => $info): $t = $info['task']; ?>
              <div style="height:44px;padding:6px 12px;border-bottom:1px solid var(--border-glass);display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:0.86rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= e($t['title']) ?>">
                  #<?= $tid ?> <?= e($t['title']) ?>
                </div>
                <div class="pt-muted" style="font-size:0.72rem;" id="ganttMeta_<?= $tid ?>">
                  <?= date('d/m', strtotime($info['start'])) ?> → <?= date('d/m', strtotime($info['end'])) ?> · <?= $info['days'] ?>d · <?= $info['progress'] ?>%
                </div>
              </div>
            <?php endforeach; ?>
          </div>

          <!-- Área do cronograma -->
          <div id="ganttTimeline" style="position:relative;width:<?= $chartW ?>px;flex-shrink:0;">
            <!-- Cabeçalho dos dias -->
            <div style="display:flex;height:40px;border-bottom:1px solid var(--border-glass);">
              <?php for ($d = 0; $d < $totalDays; $d++):
                $ts = $minTs + $d * 86400;
                $isToday = date('Y-m-d', $ts) === $todayStr;
              ?>
                <div style="width:<?= $dayPx ?>px;flex-shrink:0;text-align:center;font-size:0.7rem;padding-top:6px;border-right:1px solid rgba(255,255,255,0.05);<?= $isToday ? 'background:rgba(0,210,255,0.16);color:#00d2ff;font-weight:700;' : 'color:var(--text-muted);' ?>">
                  <div><?= date('d', $ts) ?></div>
                  <div style="font-size:0.62rem;"><?= date('M', $ts) ?></div>
                </div>
              <?php endfor; ?>
            </div>

            <!-- Linha vertical de hoje -->
            <?php if ($todayOffset >= 0 && $todayOffset < $totalDays): ?>
              <div style="position:absolute;top:40px;bottom:0;left:<?= $todayOffset * $dayPx + intdiv($dayPx, 2) ?>px;width:2px;background:rgba(0,210,255,0.45);pointer-events:none;z-index:1;"></div>
            <?php endif; ?>

            <!-- Linhas das tarefas -->
            <?php foreach ($norm as $tid => $info):
              $t = $info['task'];
              $offsetDays = (int)round((strtotime($info['start']) - $minTs) / 86400);
              $leftPx = $offsetDays * $dayPx;
              $widthPx = max($dayPx, $info['days'] * $dayPx);
              $barCol = $t['status'] === 'concluida' ? '#10b981' : ($t['status'] === 'em_andamento' ? '#0ea5e9' : '#f59e0b');
            ?>
              <div style="position:relative;height:44px;border-bottom:1px solid var(--border-glass);background-image:repeating-linear-gradient(to right, transparent, transparent <?= $dayPx - 1 ?>px, rgba(255,255,255,0.04) <?= $dayPx ?>px);">
                <div class="gantt-bar"
                     data-id="<?= $tid ?>"
                     data-start="<?= e($info['start']) ?>"
                     data-end="<?= e($info['end']) ?>"
                     data-origin-ts="<?= $minTs ?>"
                     data-day-px="<?= $dayPx ?>"
                     style="position:absolute;top:9px;left:<?= $leftPx ?>px;width:<?= $widthPx ?>px;height:26px;border-radius:6px;background:<?= $barCol ?>33;border:1px solid <?= $barCol ?>;<?= $canEdit ? 'cursor:grab;' : '' ?>overflow:hidden;user-select:none;z-index:2;display:flex;align-items:center;">
                  <!-- Preenchimento de progresso -->
                  <div style="position:absolute;left:0;top:0;bottom:0;width:<?= $info['progress'] ?>%;background:<?= $barCol ?>99;pointer-events:none;"></div>
                  <?php if ($canEdit): ?>
                    <div class="gantt-handle-l" style="position:absolute;left:0;top:0;bottom:0;width:7px;cursor:ew-resize;z-index:3;"></div>
                    <div class="gantt-handle-r" style="position:absolute;right:0;top:0;bottom:0;width:7px;cursor:ew-resize;z-index:3;"></div>
                  <?php endif; ?>
                  <span style="position:relative;z-index:2;padding:0 10px;font-size:0.74rem;font-weight:700;color:#fff;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;pointer-events:none;">
                    <?= $info['progress'] ?>% · <?= e($t['title']) ?>
                  </span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </section>

    <?php if ($canEdit): ?>
    <script>
    (function(){
      var bars = document.querySelectorAll('.gantt-bar');
      var msgEl = document.getElementById('ganttSaveMsg');
      function fmtDate(tsSec) {
        var d = new Date(tsSec * 1000);
        var y = d.getUTCFullYear();
        var m = String(d.getUTCMonth() + 1).padStart(2, '0');
        var day = String(d.getUTCDate()).padStart(2, '0');
        return y + '-' + m + '-' + day;
      }
      function fmtBr(iso) {
        var p = iso.split('-');
        return p[2] + '/' + p[1];
      }
      bars.forEach(function(bar){
        bar.addEventListener('mousedown', function(ev){
          ev.preventDefault();
          var mode = 'move';
          if (ev.target.classList.contains('gantt-handle-l')) mode = 'left';
          else if (ev.target.classList.contains('gantt-handle-r')) mode = 'right';

          var startX = ev.clientX;
          var origLeft = parseInt(bar.style.left, 10) || 0;
          var origWidth = parseInt(bar.style.width, 10) || 32;
          var dayPx = parseInt(bar.dataset.dayPx, 10) || 32;
          var originTs = parseInt(bar.dataset.originTs, 10);
          var tid = bar.dataset.id;

          function onMove(e2){
            var dx = e2.clientX - startX;
            var snapSteps = Math.round(dx / dayPx);
            var snapPx = snapSteps * dayPx;
            if (mode === 'move') {
              bar.style.left = Math.max(0, origLeft + snapPx) + 'px';
            } else if (mode === 'right') {
              bar.style.width = Math.max(dayPx, origWidth + snapPx) + 'px';
            } else if (mode === 'left') {
              var newLeft = Math.max(0, origLeft + snapPx);
              var newW = origWidth - (newLeft - origLeft);
              if (newW >= dayPx) {
                bar.style.left = newLeft + 'px';
                bar.style.width = newW + 'px';
              }
            }
          }
          function onUp(){
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
            var finalLeft = parseInt(bar.style.left, 10) || 0;
            var finalWidth = parseInt(bar.style.width, 10) || dayPx;
            var startDays = Math.round(finalLeft / dayPx);
            var durDays = Math.max(1, Math.round(finalWidth / dayPx));
            var newStart = fmtDate(originTs + startDays * 86400);
            var newEnd = fmtDate(originTs + (startDays + durDays - 1) * 86400);

            var meta = document.getElementById('ganttMeta_' + tid);
            if (meta) {
              var parts = meta.textContent.split('·');
              var progTxt = parts.length >= 3 ? parts[2].trim() : '0%';
              meta.textContent = fmtBr(newStart) + ' → ' + fmtBr(newEnd) + ' · ' + durDays + 'd · ' + progTxt;
            }

            var fd = new FormData();
            fd.append('csrf', <?= json_encode($csrf) ?>);
            fd.append('site', <?= json_encode($portal['slug']) ?>);
            fd.append('action', 'update_task_dates');
            fd.append('ajax', '1');
            fd.append('task_id', tid);
            fd.append('start_date', newStart);
            fd.append('due_date', newEnd);

            if (msgEl) msgEl.textContent = 'Salvando...';
            fetch('portal_view.php', { method: 'POST', body: fd })
              .then(function(r){ return r.json(); })
              .then(function(res){
                if (msgEl) msgEl.textContent = res.ok ? ('Salvo: ' + fmtBr(newStart) + ' → ' + fmtBr(newEnd)) : 'Erro ao salvar';
              })
              .catch(function(){
                if (msgEl) msgEl.textContent = 'Erro de conexão ao salvar';
              });
          }
          document.addEventListener('mousemove', onMove);
          document.addEventListener('mouseup', onUp);
        });
      });
    })();
    </script>
    <?php endif;
}

function portal_render_network(array $tasks, array $allTasks, array $portal, string $csrf, bool $canEdit, callable $hidden): void {
    $byId = [];
    foreach ($tasks as $t) $byId[(int)$t['id']] = $t;

    // Calcula nível topológico (ordem de execução)
    $levels = [];
    $getLevel = static function (int $id, array $visiting = []) use (&$getLevel, &$levels, $byId): int {
        if (isset($levels[$id])) return $levels[$id];
        if (isset($visiting[$id]) || !isset($byId[$id])) return 0;
        $visiting[$id] = true;
        $dep = (int)($byId[$id]['depends_on_task_id'] ?? 0);
        if ($dep > 0 && isset($byId[$dep])) {
            $levels[$id] = $getLevel($dep, $visiting) + 1;
        } else {
            $levels[$id] = 0;
        }
        return $levels[$id];
    };

    $cols = [];
    foreach ($tasks as $t) {
        $tid = (int)$t['id'];
        $lv = $getLevel($tid);
        $cols[$lv][] = $t;
    }
    ksort($cols);

    $nodeW = 200;
    $nodeH = 74;
    $colGap = 70;
    $rowGap = 24;
    $pad = 24;
    $maxRows = 1;
    foreach ($cols as $arr) $maxRows = max($maxRows, count($arr));
    $numCols = max(1, count($cols));
    $svgW = $pad * 2 + $numCols * $nodeW + max(0, $numCols - 1) * $colGap;
    $svgH = $pad * 2 + $maxRows * $nodeH + max(0, $maxRows - 1) * $rowGap;

    $pos = [];
    $colIdx = 0;
    foreach ($cols as $lv => $arr) {
        $x = $pad + $colIdx * ($nodeW + $colGap);
        foreach ($arr as $rIdx => $t) {
            $y = $pad + $rIdx * ($nodeH + $rowGap);
            $pos[(int)$t['id']] = ['x' => $x, 'y' => $y, 't' => $t];
        }
        $colIdx++;
    }
    ?>
    <?php if ($canEdit && count($allTasks) >= 2): ?>
    <section class="pt-panel" style="padding:14px 18px;">
      <form method="post" class="pt-inline-form">
        <?= $hidden('link_tasks', ['tab' => 'network']) ?>
        <strong>🔗 Ligar Tarefas:</strong>
        <select class="sr-input" name="depends_on_task_id">
          <option value="0">— Remover dependência —</option>
          <?php foreach ($allTasks as $at): ?>
            <option value="<?= (int)$at['id'] ?>">Predecessora: #<?= (int)$at['id'] ?> <?= e($at['title']) ?></option>
          <?php endforeach; ?>
        </select>
        <span>→</span>
        <select class="sr-input" name="task_id" required>
          <?php foreach ($allTasks as $at): ?>
            <option value="<?= (int)$at['id'] ?>">Dependente: #<?= (int)$at['id'] ?> <?= e($at['title']) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="sr-btn sr-btn-primary sr-btn-sm">Aplicar ligação</button>
      </form>
    </section>
    <?php endif; ?>

    <section class="pt-panel">
      <div class="pt-panel-head">
        <div>
          <h2>🕸️ Diagrama de Rede (Dependências e Ordem de Execução)</h2>
          <p class="pt-muted pt-small">Fluxo da esquerda para a direita mostrando predecessoras e sucessoras.</p>
        </div>
      </div>

      <?php if (!$tasks): ?>
        <p class="pt-muted">Nenhuma tarefa encontrada para exibir no Diagrama de Rede.</p>
      <?php else: ?>
        <div style="overflow:auto;border:1px solid var(--border-glass);border-radius:10px;background:rgba(0,0,0,0.18);">
          <svg width="<?= $svgW ?>" height="<?= $svgH ?>" style="display:block;">
            <defs>
              <marker id="netArrow" markerWidth="10" markerHeight="10" refX="8" refY="3" orient="auto">
                <path d="M0,0 L0,6 L9,3 z" fill="#38bdf8" />
              </marker>
            </defs>

            <?php foreach ($pos as $tid => $p):
              $dep = (int)($p['t']['depends_on_task_id'] ?? 0);
              if ($dep > 0 && isset($pos[$dep])):
                $x1 = $pos[$dep]['x'] + $nodeW;
                $y1 = $pos[$dep]['y'] + intdiv($nodeH, 2);
                $x2 = $p['x'];
                $y2 = $p['y'] + intdiv($nodeH, 2);
                $cx1 = $x1 + intdiv($colGap, 2);
                $cx2 = $x2 - intdiv($colGap, 2);
            ?>
              <path d="M<?= $x1 ?>,<?= $y1 ?> C<?= $cx1 ?>,<?= $y1 ?> <?= $cx2 ?>,<?= $y2 ?> <?= $x2 ?>,<?= $y2 ?>"
                    fill="none" stroke="#38bdf8" stroke-width="2" marker-end="url(#netArrow)" />
            <?php endif; endforeach; ?>

            <?php foreach ($pos as $tid => $p):
              $t = $p['t'];
              [$s, $e, $days, $prog] = portal_task_dates_norm($t);
              $stroke = $t['status'] === 'concluida' ? '#10b981' : ($t['status'] === 'em_andamento' ? '#0ea5e9' : '#f59e0b');
            ?>
              <g transform="translate(<?= $p['x'] ?>,<?= $p['y'] ?>)">
                <rect width="<?= $nodeW ?>" height="<?= $nodeH ?>" rx="10" fill="#0f172a" stroke="<?= $stroke ?>" stroke-width="2" />
                <text x="12" y="22" fill="#e2e8f0" font-size="12" font-weight="700">#<?= $tid ?> <?= e(mb_strimwidth((string)$t['title'], 0, 22, '…')) ?></text>
                <text x="12" y="42" fill="#94a3b8" font-size="11">👤 <?= e(mb_strimwidth((string)($t['assignee_name'] ?: 'Sem resp.'), 0, 22, '…')) ?></text>
                <text x="12" y="60" fill="<?= $stroke ?>" font-size="11" font-weight="600"><?= $days ?>d · <?= $prog ?>% · <?= e(PORTAL_TASK_STATUSES[$t['status']] ?? $t['status']) ?></text>
              </g>
            <?php endforeach; ?>
          </svg>
        </div>
      <?php endif; ?>
    </section>
    <?php
}

function portal_render_resources(array $tasks, array $portalMembers): void {
    $res = [];
    foreach ($portalMembers as $pm) {
        $res[(int)$pm['id']] = ['name' => $pm['name'], 'count' => 0, 'open' => 0, 'hours' => 0.0, 'cost' => 0.0];
    }
    $res[0] = ['name' => 'Sem responsável', 'count' => 0, 'open' => 0, 'hours' => 0.0, 'cost' => 0.0];

    foreach ($tasks as $t) {
        $uid = (int)($t['assigned_to'] ?? 0);
        if (!isset($res[$uid])) {
            $res[$uid] = ['name' => (string)($t['assignee_name'] ?: 'Usuário #' . $uid), 'count' => 0, 'open' => 0, 'hours' => 0.0, 'cost' => 0.0];
        }
        $res[$uid]['count']++;
        if (($t['status'] ?? '') !== 'concluida') $res[$uid]['open']++;
        $hrs = (float)($t['estimated_hours'] ?? 0);
        if ($hrs <= 0) $hrs = 4.0; // estimativa padrão caso não preenchido
        $res[$uid]['hours'] += $hrs;
        $res[$uid]['cost'] += (float)($t['estimated_cost'] ?? 0);
    }

    $maxHours = 40.0;
    foreach ($res as $r) {
        if ($r['hours'] > $maxHours) $maxHours = $r['hours'];
    }
    ?>
    <section class="pt-panel">
      <div class="pt-panel-head">
        <div>
          <h2>👥 Gráfico de Recursos (Carga de Trabalho, Alocação e Custo)</h2>
          <p class="pt-muted pt-small">Capacidade de referência: 40h. Recursos acima de 40h ou com 4+ tarefas abertas são sinalizados com alerta de sobrecarga.</p>
        </div>
      </div>

      <?php foreach ($res as $uid => $r):
        if ($uid === 0 && $r['count'] === 0) continue;
        $pct = min(100, (int)round(($r['hours'] / max(1.0, $maxHours)) * 100));
        $overloaded = ($r['hours'] > 40.0) || ($r['open'] >= 4);
        $barColor = $overloaded ? '#ef4444' : '#0ea5e9';
      ?>
        <div style="padding:12px 0;border-bottom:1px solid var(--border-glass);">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px;">
            <div>
              <strong>👤 <?= e($r['name']) ?></strong>
              <?php if ($overloaded): ?>
                <span class="sr-badge" style="color:#fca5a5;border-color:rgba(239,68,68,.5);background:rgba(239,68,68,.15);">⚠️ Sobrecarga</span>
              <?php endif; ?>
            </div>
            <div class="pt-muted pt-small">
              <?= $r['count'] ?> tarefa(s) (<?= $r['open'] ?> aberta(s)) ·
              <strong><?= number_format($r['hours'], 1, ',', '.') ?>h</strong>
              <?php if ($r['cost'] > 0): ?> · Custo: <strong>R$ <?= number_format($r['cost'], 2, ',', '.') ?></strong><?php endif; ?>
            </div>
          </div>
          <div style="height:14px;background:rgba(255,255,255,0.06);border-radius:999px;overflow:hidden;">
            <div style="height:100%;width:<?= $pct ?>%;background:<?= $barColor ?>;border-radius:999px;transition:width .2s;"></div>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
    <?php
}
