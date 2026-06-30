<?php if (isset($component)) { $__componentOriginal8e2ce59650f81721f93fef32250174d77c3531da = $component; } ?>
<?php $component = App\View\Components\AppLayout::resolve([] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? (array) $attributes->getIterator() : [])); ?>
<?php $component->withName('app-layout'); ?>
<?php if ($component->shouldRender()): ?>
<?php $__env->startComponent($component->resolveView(), $component->data()); ?>
<?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag && $constructor = (new ReflectionClass(App\View\Components\AppLayout::class))->getConstructor()): ?>
<?php $attributes = $attributes->except(collect($constructor->getParameters())->map->getName()->all()); ?>
<?php endif; ?>
<?php $component->withAttributes([]); ?>

<?php
    // Gradient palette for the KPI icon tiles, keyed by card position.
    $grad = [
        ['#7c3aed', '#a855f7'], // violet
        ['#2563eb', '#3b82f6'], // blue
        ['#059669', '#10b981'], // emerald
        ['#ea580c', '#f59e0b'], // amber
        ['#0891b2', '#22d3ee'], // cyan
        ['#db2777', '#f472b6'], // pink
    ];
    $firstName = \Illuminate\Support\Str::before(optional(auth()->user())->name ?? 'there', ' ');
?>
<style>
  .fkd-wrap {
    padding: 24px 28px 40px;
    font-family: 'Inter', 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
    color: #0f172a;
  }

  /* ---- header ---- */
  .fkd-head { display: flex; align-items: flex-end; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 24px; }
  .fkd-head h1 { font-size: 1.7rem; font-weight: 800; letter-spacing: -0.02em; margin: 0; color: #0f172a; }
  .fkd-head .fkd-greet { font-size: .9rem; color: #64748b; margin-top: 4px; }
  .fkd-pill {
    display: inline-flex; align-items: center; gap: 7px;
    color: #fff; font-weight: 600; font-size: .8rem;
    background: linear-gradient(135deg, #7c3aed, #a855f7);
    padding: 8px 15px; border-radius: 30px; box-shadow: 0 8px 18px -6px rgba(124,58,237,.6);
  }
  .fkd-dot { width: 8px; height: 8px; border-radius: 50%; background: #c4f0d4; box-shadow: 0 0 0 0 rgba(196,240,212,.8); animation: fkdPulse 1.8s infinite; }
  @keyframes fkdPulse { 0%{box-shadow:0 0 0 0 rgba(196,240,212,.7);} 70%{box-shadow:0 0 0 7px rgba(196,240,212,0);} 100%{box-shadow:0 0 0 0 rgba(196,240,212,0);} }

  /* ---- KPI cards ---- */
  .fkd-cards { display: grid; grid-template-columns: repeat(6, 1fr); gap: 18px; margin-bottom: 22px; }
  @media (max-width: 1400px) { .fkd-cards { grid-template-columns: repeat(3, 1fr); } }
  @media (max-width: 760px)  { .fkd-cards { grid-template-columns: repeat(2, 1fr); } }
  .fkd-card {
    background: #fff; border-radius: 20px; padding: 20px;
    border: 1px solid #eef1f6;
    box-shadow: 0 10px 30px -16px rgba(15,23,42,.18);
    transition: transform .18s ease, box-shadow .18s ease;
    animation: fkdUp .5s cubic-bezier(.2,.7,.3,1) both;
  }
  .fkd-card:hover { transform: translateY(-4px); box-shadow: 0 18px 38px -16px rgba(15,23,42,.28); }
  .fkd-ico {
    width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--c1), var(--c2)); color: #fff;
    box-shadow: 0 10px 18px -8px var(--c2); margin-bottom: 14px;
  }
  .fkd-ico .material-icons { font-size: 26px; }
  .fkd-val { font-size: 1.65rem; font-weight: 800; letter-spacing: -0.02em; color: #0f172a; line-height: 1.05; white-space: nowrap; }
  .fkd-lbl { font-size: .72rem; color: #94a3b8; margin-top: 6px; text-transform: uppercase; letter-spacing: .04em; font-weight: 600; }

  /* ---- panels ---- */
  .fkd-grid  { display: grid; grid-template-columns: 1.7fr 1fr; gap: 20px; margin-bottom: 20px; }
  .fkd-grid2 { display: grid; grid-template-columns: 1fr 1.2fr; gap: 20px; }
  @media (max-width: 1000px) { .fkd-grid, .fkd-grid2 { grid-template-columns: 1fr; } }
  .fkd-panel {
    background: #fff; border-radius: 20px; padding: 22px 24px; border: 1px solid #eef1f6;
    box-shadow: 0 10px 30px -16px rgba(15,23,42,.18);
    animation: fkdUp .5s cubic-bezier(.2,.7,.3,1) both;
  }
  .fkd-ptitle { display: flex; align-items: center; gap: 10px; margin: 0 0 18px; font-size: 1.02rem; font-weight: 700; color: #1e293b; }
  .fkd-ptitle::before { content: ''; width: 4px; height: 18px; border-radius: 4px; background: linear-gradient(180deg, #7c3aed, #a855f7); }
  .fkd-chartbox { position: relative; height: 290px; }

  /* ---- table ---- */
  table.fkd-table { width: 100%; border-collapse: collapse; font-size: .86rem; }
  table.fkd-table th {
    text-align: left; color: #94a3b8; font-weight: 700; padding: 0 10px 10px;
    border-bottom: 1px solid #eef1f6; font-size: .68rem; text-transform: uppercase; letter-spacing: .05em;
  }
  table.fkd-table td { padding: 12px 10px; border-bottom: 1px solid #f5f7fa; color: #334155; }
  table.fkd-table tbody tr:last-child td { border-bottom: none; }
  table.fkd-table td.num { text-align: right; font-variant-numeric: tabular-nums; font-weight: 700; color: #0f172a; }
  table.fkd-table tbody tr { transition: background .15s; }
  table.fkd-table tbody tr:hover td { background: #faf7ff; }
  .fkd-rank { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 7px;
              background: #f1ecfb; color: #7c3aed; font-weight: 700; font-size: .72rem; margin-right: 9px; }
  .fkd-badge { font-size: .68rem; padding: 3px 9px; border-radius: 20px; background: #eef2f7; color: #475569; white-space: nowrap; font-weight: 600; }

  @keyframes fkdUp { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
</style>

<div class="fkd-wrap">
  <div class="fkd-head">
    <div>
      <h1>Gajra Command Center</h1>
      <div class="fkd-greet">Welcome back, <?php echo e($firstName); ?> 👋 — here's how the business is tracking.</div>
    </div>
    <span class="fkd-pill"><span class="fkd-dot"></span> Live data · <?php echo e($fyLabel); ?></span>
  </div>

  
  <div class="fkd-cards">
    <?php $__empty_1 = true; $__currentLoopData = $cards; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
      <?php $g = $grad[$loop->index % count($grad)]; ?>
      <div class="fkd-card" style="animation-delay: <?php echo e($loop->index * 60); ?>ms;">
        <div class="fkd-ico" style="--c1: <?php echo e($g[0]); ?>; --c2: <?php echo e($g[1]); ?>;"><i class="material-icons"><?php echo e($c['icon']); ?></i></div>
        <div class="fkd-val"><?php echo e($c['value']); ?></div>
        <div class="fkd-lbl"><?php echo e($c['label']); ?></div>
      </div>
    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
      <div class="fkd-card">Dashboard data is temporarily unavailable.</div>
    <?php endif; ?>
  </div>

  
  <div class="fkd-grid">
    <div class="fkd-panel" style="animation-delay:.18s;">
      <h3 class="fkd-ptitle">Monthly Sales — <?php echo e($fyLabel); ?></h3>
      <div class="fkd-chartbox"><canvas id="fkdMonth"></canvas></div>
    </div>
    <div class="fkd-panel" style="animation-delay:.24s;">
      <h3 class="fkd-ptitle">Sales by Category</h3>
      <div class="fkd-chartbox"><canvas id="fkdCat"></canvas></div>
    </div>
  </div>

  
  <div class="fkd-grid2">
    <div class="fkd-panel" style="animation-delay:.3s;">
      <h3 class="fkd-ptitle">Sales by Zone</h3>
      <div class="fkd-chartbox"><canvas id="fkdZone"></canvas></div>
    </div>
    <div class="fkd-panel" style="animation-delay:.36s;">
      <h3 class="fkd-ptitle">Top Partners — <?php echo e($fyLabel); ?></h3>
      <table class="fkd-table">
        <thead>
          <tr><th>Partner</th><th>Type</th><th>State</th><th style="text-align:right">Sales</th><th style="text-align:right">Orders</th></tr>
        </thead>
        <tbody>
          <?php $__empty_1 = true; $__currentLoopData = $topPartners; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $p): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
            <tr>
              <td><span class="fkd-rank"><?php echo e($loop->iteration); ?></span><?php echo e(\Illuminate\Support\Str::limit($p['name'] ?? '—', 28)); ?></td>
              <td><span class="fkd-badge"><?php echo e($p['type'] ?? '—'); ?></span></td>
              <td><?php echo e($p['state'] ?? '—'); ?></td>
              <td class="num"><?php echo e($p['value']); ?></td>
              <td class="num"><?php echo e(number_format($p['orders'])); ?></td>
            </tr>
          <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
            <tr><td colspan="5" style="text-align:center;color:#94a3b8;padding:24px;">No data for this window.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
window.addEventListener('load', function () {
  if (typeof Chart === 'undefined') return; // Chart.js comes from the chat panel; degrade gracefully
  Chart.defaults.font.family = "'Inter','Segoe UI',sans-serif";
  Chart.defaults.color = '#64748b';

  function inrAxis(v) {
    v = Number(v) || 0;
    if (v >= 1e7) return '₹' + (v / 1e7).toFixed(1) + 'Cr';
    if (v >= 1e5) return '₹' + (v / 1e5).toFixed(1) + 'L';
    return '₹' + v;
  }
  // Build a linear gradient fill for bars.
  function grad(canvas, x2, y2, c1, c2) {
    var g = canvas.getContext('2d').createLinearGradient(0, 0, x2, y2);
    g.addColorStop(0, c1); g.addColorStop(1, c2); return g;
  }

  // Monthly sales — vertical violet gradient bars
  var m = document.getElementById('fkdMonth');
  if (m) new Chart(m, {
    type: 'bar',
    data: { labels: <?php echo json_encode($monthLabels, 15, 512) ?>, datasets: [{
      label: 'Sales', data: <?php echo json_encode($monthValues, 15, 512) ?>,
      backgroundColor: grad(m, 0, 300, '#a855f7', '#7c3aed'),
      borderRadius: 8, borderSkipped: false, maxBarThickness: 34
    }] },
    options: { responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return inrAxis(c.raw); } } } },
      scales: { y: { beginAtZero: true, border: { display: false }, grid: { color: '#f1f5f9' }, ticks: { callback: inrAxis } },
                x: { border: { display: false }, grid: { display: false } } } }
  });

  // Sales by category — modern doughnut with center total
  var catVals = <?php echo json_encode($catValues, 15, 512) ?>;
  var catTotal = catVals.reduce(function (a, b) { return a + (Number(b) || 0); }, 0);
  var centerTotal = {
    id: 'centerTotal',
    afterDraw: function (chart) {
      try {
        var a = chart.chartArea; if (!a) return;
        var ctx = chart.ctx, x = (a.left + a.right) / 2, y = (a.top + a.bottom) / 2;
        ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.fillStyle = '#0f172a'; ctx.font = '800 21px Inter, sans-serif';
        ctx.fillText(inrAxis(catTotal), x, y - 7);
        ctx.fillStyle = '#94a3b8'; ctx.font = '600 11px Inter, sans-serif';
        ctx.fillText('Total Sales', x, y + 14); ctx.restore();
      } catch (e) {}
    }
  };
  var c = document.getElementById('fkdCat');
  if (c) new Chart(c, {
    type: 'doughnut',
    data: { labels: <?php echo json_encode($catLabels, 15, 512) ?>, datasets: [{
      data: catVals,
      backgroundColor: ['#7c3aed', '#2563eb', '#10b981', '#f59e0b', '#ec4899', '#06b6d4', '#8b5cf6', '#f43f5e'],
      borderWidth: 3, borderColor: '#fff', hoverOffset: 8
    }] },
    options: { responsive: true, maintainAspectRatio: false, cutout: '66%',
      plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, usePointStyle: true, pointStyle: 'circle', padding: 14, font: { size: 11 } } },
                 tooltip: { callbacks: { label: function (ctx) { return ' ' + ctx.label + ': ' + inrAxis(ctx.raw); } } } } },
    plugins: [centerTotal]
  });

  // Sales by zone — horizontal blue gradient bars
  var z = document.getElementById('fkdZone');
  if (z) new Chart(z, {
    type: 'bar',
    data: { labels: <?php echo json_encode($zoneLabels, 15, 512) ?>, datasets: [{
      label: 'Sales', data: <?php echo json_encode($zoneValues, 15, 512) ?>,
      backgroundColor: grad(z, 420, 0, '#1d4ed8', '#60a5fa'),
      borderRadius: 8, borderSkipped: false, maxBarThickness: 26
    }] },
    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return inrAxis(c.raw); } } } },
      scales: { x: { beginAtZero: true, border: { display: false }, grid: { color: '#f1f5f9' }, ticks: { callback: inrAxis } },
                y: { border: { display: false }, grid: { display: false } } } }
  });
});
</script>
 <?php echo $__env->renderComponent(); ?>
<?php endif; ?>
<?php if (isset($__componentOriginal8e2ce59650f81721f93fef32250174d77c3531da)): ?>
<?php $component = $__componentOriginal8e2ce59650f81721f93fef32250174d77c3531da; ?>
<?php unset($__componentOriginal8e2ce59650f81721f93fef32250174d77c3531da); ?>
<?php endif; ?>
<?php /**PATH /Users/asitshrivastava/Desktop/Fkdev/Gajra-Pilot/gajra-pr/resources/views/dashboard/index.blade.php ENDPATH**/ ?>