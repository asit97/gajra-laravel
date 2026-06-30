{{--
    Floating AI chat panel — natural-language query over Gajra data.

    Loaded from layouts/app.blade.php just before </body>.

    Self-contained: all CSS, HTML, and JS in this one file. Uses:
      - jQuery (already in the theme) for AJAX + DOM
      - Chart.js via CDN for bar/pie rendering
      - The /api/ai/query endpoint we built today

    Namespacing: everything is prefixed .fk-ai- so it can never collide with
    the Material Dashboard theme CSS.
--}}

<style>
  /* --------- floating launcher button --------- */
  .fk-ai-launcher {
    position: fixed; bottom: 24px; right: 24px; z-index: 9998;
    width: 60px; height: 60px; border-radius: 50%; border: none;
    background: linear-gradient(135deg, #6a1b9a 0%, #8e24aa 100%);
    color: white; font-size: 28px; cursor: pointer;
    box-shadow: 0 4px 18px rgba(106, 27, 154, 0.45);
    transition: transform 0.2s ease, box-shadow 0.2s ease;
  }
  .fk-ai-launcher:hover { transform: scale(1.08); box-shadow: 0 6px 22px rgba(106, 27, 154, 0.6); }
  .fk-ai-launcher-label {
    position: absolute; right: 72px; top: 50%; transform: translateY(-50%);
    white-space: nowrap; background: #212529; color: #fff;
    padding: 6px 12px; border-radius: 14px; font-size: 0.8rem;
    opacity: 0; pointer-events: none; transition: opacity 0.2s;
  }
  .fk-ai-launcher:hover .fk-ai-launcher-label { opacity: 1; }

  /* --------- main panel --------- */
  .fk-ai-panel {
    position: fixed; bottom: 24px; right: 24px; z-index: 9999;
    width: 440px; max-width: calc(100vw - 32px);
    height: 640px; max-height: calc(100vh - 48px);
    background: #ffffff; border-radius: 14px;
    box-shadow: 0 8px 40px rgba(0, 0, 0, 0.22);
    display: none; flex-direction: column; overflow: hidden;
    font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
    /* Smooth transitions when toggling between compact and expanded */
    transition: width 0.25s ease, height 0.25s ease,
                bottom 0.25s ease, right 0.25s ease, border-radius 0.25s ease;
  }
  .fk-ai-panel.fk-ai-open { display: flex; }

  /* --------- EXPANDED mode (85% viewport, centered) --------- */
  .fk-ai-panel.fk-ai-expanded {
    width: 85vw; max-width: 85vw;
    height: 85vh; max-height: 85vh;
    bottom: 7.5vh; right: 7.5vw;     /* centers in the 85% viewport box */
    border-radius: 16px;
  }
  /* In expanded mode, give charts and tables proportionally more room. */
  .fk-ai-panel.fk-ai-expanded .fk-ai-chart-wrap {
    height: min(480px, 55vh);         /* was 260px — now ~1.85× */
  }
  .fk-ai-panel.fk-ai-expanded .fk-ai-table-wrap {
    max-height: 55vh;                 /* was 340px */
  }
  .fk-ai-panel.fk-ai-expanded .fk-ai-msg-a {
    font-size: 0.92rem;               /* slightly larger for readability */
  }
  .fk-ai-panel.fk-ai-expanded .fk-ai-body {
    padding: 22px 28px;               /* extra breathing room */
    gap: 16px;
  }
  .fk-ai-panel.fk-ai-expanded table.fk-ai-table { font-size: 0.88rem; }
  .fk-ai-panel.fk-ai-expanded table.fk-ai-table th,
  .fk-ai-panel.fk-ai-expanded table.fk-ai-table td { padding: 8px 12px; }

  .fk-ai-header {
    background: linear-gradient(135deg, #6a1b9a 0%, #8e24aa 100%);
    color: white; padding: 14px 18px;
    display: flex; align-items: center; justify-content: space-between;
  }
  .fk-ai-header h3 { margin: 0; font-size: 1.05rem; font-weight: 600; }
  .fk-ai-header .fk-ai-subtitle { font-size: 0.75rem; opacity: 0.85; margin-top: 2px; }
  .fk-ai-header-actions { display: flex; align-items: center; gap: 4px; }
  .fk-ai-iconbtn {
    background: transparent; border: none; color: white; cursor: pointer;
    padding: 0; width: 30px; height: 30px; line-height: 30px;
    border-radius: 15px; font-size: 16px; text-align: center;
  }
  .fk-ai-iconbtn:hover { background: rgba(255,255,255,0.15); }
  .fk-ai-close { font-size: 22px; }
  /* The expand icon is a stateful pair: shows ⤢ when compact, ⤡ when expanded. */
  .fk-ai-expand-icon::before { content: '⤢'; }
  .fk-ai-panel.fk-ai-expanded .fk-ai-expand-icon::before { content: '⤡'; }

  .fk-ai-body {
    flex: 1; overflow-y: auto; padding: 16px;
    background: #f8f9fa; display: flex; flex-direction: column; gap: 12px;
  }

  .fk-ai-starter {
    color: #546e7a; font-size: 0.85rem; margin-bottom: 4px;
  }
  .fk-ai-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 4px; }
  .fk-ai-chip {
    background: white; border: 1px solid #ce93d8; color: #6a1b9a;
    padding: 5px 11px; border-radius: 14px; font-size: 0.78rem;
    cursor: pointer; transition: background 0.15s;
  }
  .fk-ai-chip:hover { background: #f3e5f5; }

  /* Each Q+A pair is one message block */
  .fk-ai-msg-q {
    align-self: flex-end; max-width: 85%;
    background: #6a1b9a; color: white;
    padding: 8px 13px; border-radius: 14px 14px 4px 14px;
    font-size: 0.9rem; line-height: 1.35;
  }
  .fk-ai-msg-a {
    align-self: flex-start; width: 100%;
    background: white; color: #212529;
    padding: 12px 14px; border-radius: 4px 14px 14px 14px;
    border: 1px solid #e0e0e0; font-size: 0.88rem;
  }
  .fk-ai-msg-a .fk-ai-msg-meta {
    color: #9e9e9e; font-size: 0.72rem; margin-bottom: 8px;
    display: flex; justify-content: space-between; align-items: center;
  }
  .fk-ai-msg-a .fk-ai-msg-template {
    background: #f3e5f5; color: #6a1b9a; padding: 1px 7px;
    border-radius: 6px; font-weight: 500;
  }

  /* Conversational answer text (free-form path + chit-chat) */
  .fk-ai-answer {
    font-size: 0.95rem; line-height: 1.5; color: #1a1a2e;
    margin-bottom: 10px; white-space: pre-wrap;
  }
  .fk-ai-panel.fk-ai-expanded .fk-ai-answer { font-size: 1.02rem; }
  .fk-ai-resultcount { color: #546e7a; font-size: 0.8rem; margin: 6px 0 2px; }

  /* Table rendering */
  .fk-ai-table-wrap { overflow-x: auto; max-height: 340px; }
  table.fk-ai-table {
    width: 100%; border-collapse: collapse; font-size: 0.82rem;
  }
  table.fk-ai-table th {
    background: #eceff1; color: #37474f; font-weight: 600;
    padding: 6px 8px; text-align: left; position: sticky; top: 0;
    border-bottom: 1px solid #b0bec5;
  }
  table.fk-ai-table td {
    padding: 6px 8px; border-bottom: 1px solid #eceff1;
  }
  table.fk-ai-table tr:hover td { background: #fafafa; }
  table.fk-ai-table td.fk-ai-num { text-align: right; font-variant-numeric: tabular-nums; }

  /* Chart containers */
  .fk-ai-chart-wrap { width: 100%; height: 260px; margin-top: 4px; }

  /* States */
  .fk-ai-state {
    padding: 10px 12px; border-radius: 8px; font-size: 0.85rem;
  }
  .fk-ai-state-loading { background: #e3f2fd; color: #0d47a1; }
  .fk-ai-state-error   { background: #ffebee; color: #b71c1c; }
  .fk-ai-state-fallback{ background: #fff8e1; color: #6c4a00; border: 1px solid #ffe082; }
  .fk-ai-state-empty   { background: #f5f5f5; color: #546e7a; }

  /* Footer / input */
  .fk-ai-footer {
    border-top: 1px solid #e0e0e0; padding: 12px; background: white;
    display: flex; gap: 8px; align-items: center;
  }
  .fk-ai-input {
    flex: 1; border: 1px solid #bdbdbd; border-radius: 20px;
    padding: 9px 14px; font-size: 0.9rem; outline: none;
    color: #212529; background: white;
  }
  .fk-ai-input:focus { border-color: #6a1b9a; box-shadow: 0 0 0 3px rgba(106,27,154,0.12); }
  .fk-ai-send {
    background: #6a1b9a; color: white; border: none;
    width: 40px; height: 40px; border-radius: 50%; cursor: pointer;
    font-size: 16px; flex-shrink: 0;
  }
  .fk-ai-send:hover { background: #4a148c; }
  .fk-ai-send:disabled { background: #bdbdbd; cursor: not-allowed; }

  /* Thin spinner for loading */
  .fk-ai-spinner {
    width: 14px; height: 14px; border: 2px solid #90caf9;
    border-top-color: transparent; border-radius: 50%;
    display: inline-block; animation: fk-ai-spin 0.8s linear infinite;
    vertical-align: -2px; margin-right: 6px;
  }
  @keyframes fk-ai-spin { to { transform: rotate(360deg); } }

  /* Mobile: full-screen panel; expand button is useless there, hide it */
  @media (max-width: 500px) {
    .fk-ai-panel, .fk-ai-panel.fk-ai-expanded {
      bottom: 0; right: 0; width: 100vw; height: 100vh;
      max-width: 100vw; max-height: 100vh; border-radius: 0;
    }
    .fk-ai-launcher { bottom: 16px; right: 16px; width: 52px; height: 52px; font-size: 24px; }
    #fkAiExpand { display: none; }
  }
</style>

{{-- Launcher button (always visible) --}}
<button type="button" class="fk-ai-launcher" id="fkAiLauncher" aria-label="Open AI assistant">
  ✨<span class="fk-ai-launcher-label">Ask FieldKonnect AI</span>
</button>

{{-- The chat panel --}}
<div class="fk-ai-panel" id="fkAiPanel" role="dialog" aria-labelledby="fkAiTitle">
  <div class="fk-ai-header">
    <div>
      <h3 id="fkAiTitle">✨ Ask FieldKonnect AI</h3>
      <div class="fk-ai-subtitle">Natural-language queries on your live data</div>
    </div>
    <div class="fk-ai-header-actions">
      {{-- Expand / compact toggle. Icon flips via the .fk-ai-expanded class on the panel. --}}
      <button type="button" class="fk-ai-iconbtn" id="fkAiExpand"
              title="Expand / compact (larger for detailed analysis)"
              aria-label="Toggle panel size"><span class="fk-ai-expand-icon"></span></button>
      <button type="button" class="fk-ai-iconbtn fk-ai-close" id="fkAiClose" aria-label="Close">×</button>
    </div>
  </div>

  <div class="fk-ai-body" id="fkAiBody">
    {{-- Seeded with a starter message + chips --}}
    <div class="fk-ai-msg-a">
      <div class="fk-ai-starter">Hi! Ask me anything about your sales, visits, partners, or loyalty data. Try one of these, or type your own question:</div>
      {{-- Starter chips: a mix of instant template questions and free-form ones
           (✨) that exercise the "ask anything" path. All chosen to land on real
           Gajra data (orders richest FY25–26, scans FY24–25, redemptions FY25–26).
           Change these if you switch to a client with different data windows. --}}
      <div class="fk-ai-chips" id="fkAiChips">
        <span class="fk-ai-chip" data-q="Top 5 salespeople last month">Top 5 salespeople last month</span>
        <span class="fk-ai-chip" data-q="Zone leaderboard last fy">Zone leaderboard last FY</span>
        <span class="fk-ai-chip" data-q="Top 10 selling skus last fy">Top SKUs last FY</span>
        <span class="fk-ai-chip" data-q="Total sales by product category in last fy">Sales by category ✨</span>
        <span class="fk-ai-chip" data-q="Top 10 partners by total purchase value in last fy">Top partners ✨</span>
        <span class="fk-ai-chip" data-q="Loyalty redemptions by state in last fy">Redemptions by state ✨</span>
        <span class="fk-ai-chip" data-q="How many mechanics, retailers and workshops do we have?">Partner mix ✨</span>
        <span class="fk-ai-chip" data-q="Top mechanics by qr scans in fy 2024-25">Top mechanics (scans)</span>
      </div>
    </div>
  </div>

  <div class="fk-ai-footer">
    <input type="text" class="fk-ai-input" id="fkAiInput"
           placeholder='Try: "top 5 salespeople this month"' autocomplete="off" />
    <button type="button" class="fk-ai-send" id="fkAiSend" title="Send">➤</button>
  </div>
</div>

{{-- Chart.js (UMD, small) — only one CDN include on the page --}}
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<script>
(function () {
  'use strict';

  // ---------- helpers ----------
  var CSRF = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
  var $panel    = $('#fkAiPanel');
  var $launcher = $('#fkAiLauncher');
  var $body     = $('#fkAiBody');
  var $input    = $('#fkAiInput');
  var $send     = $('#fkAiSend');
  var chartCounter = 0;  // ensures unique canvas ids

  function open()  { $panel.addClass('fk-ai-open'); $launcher.hide(); setTimeout(function(){$input.focus();}, 150); }
  function close() { $panel.removeClass('fk-ai-open'); $launcher.show(); }

  // Format numbers for Indian locale (with lakh/crore awareness for very large)
  function fmtNumber(v) {
    if (v === null || v === undefined || v === '') return '—';
    if (typeof v !== 'number') v = parseFloat(v);
    if (isNaN(v)) return '—';
    return v.toLocaleString('en-IN');
  }
  function fmtCurrency(v) {
    if (v === null || v === undefined || v === '') return '—';
    if (typeof v !== 'number') v = parseFloat(v);
    if (isNaN(v)) return '—';
    if (v >= 10000000) return '₹' + (v / 10000000).toFixed(2).replace(/\.?0+$/, '') + ' Cr';
    if (v >= 100000)   return '₹' + (v / 100000).toFixed(2).replace(/\.?0+$/, '') + ' L';
    return '₹' + v.toLocaleString('en-IN');
  }
  function fmtPercent(v) {
    if (v === null || v === undefined || v === '') return '—';
    return v + '%';
  }
  function fmtDate(v) {
    if (!v || v === '—') return v || '—';
    try {
      var d = new Date(v);
      if (isNaN(d.getTime())) return v;
      return d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
    } catch (e) { return v; }
  }
  function fmtCell(val, type) {
    switch (type) {
      case 'currency': return fmtCurrency(val);
      case 'percent':  return fmtPercent(val);
      case 'integer':  return fmtNumber(val);
      case 'date':     return fmtDate(val);
      default:         return val === null || val === '' ? '—' : String(val);
    }
  }
  function escHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
    });
  }

  // ---------- render result as table ----------
  function renderTable(columns, rows) {
    var html = '<div class="fk-ai-table-wrap"><table class="fk-ai-table"><thead><tr>';
    columns.forEach(function (c) { html += '<th>' + escHtml(c.label) + '</th>'; });
    html += '</tr></thead><tbody>';
    rows.forEach(function (r) {
      html += '<tr>';
      columns.forEach(function (c) {
        var numClass = (c.type === 'integer' || c.type === 'currency' || c.type === 'percent') ? ' class="fk-ai-num"' : '';
        html += '<td' + numClass + '>' + escHtml(fmtCell(r[c.name], c.type)) + '</td>';
      });
      html += '</tr>';
    });
    html += '</tbody></table></div>';
    return html;
  }

  // ---------- render chart (bar or pie) ----------
  function renderChart(columns, rows, kind) {
    chartCounter++;
    var id = 'fk-ai-chart-' + chartCounter;
    // X axis = first non-numeric column; Y = first currency/integer column.
    var labelCol = columns.find(function (c) { return c.type === 'string'; }) || columns[0];
    var valueCol = columns.find(function (c) { return c.type === 'currency' || c.type === 'integer'; }) || columns[1];
    var labels = rows.map(function (r) { return String(r[labelCol.name] || '—'); });
    var data   = rows.map(function (r) { return Number(r[valueCol.name] || 0); });

    setTimeout(function () {
      var ctx = document.getElementById(id);
      if (!ctx) return;
      new Chart(ctx.getContext('2d'), {
        type: kind === 'pie' ? 'pie' : 'bar',
        data: {
          labels: labels,
          datasets: [{
            label: valueCol.label,
            data: data,
            backgroundColor: kind === 'pie'
              ? ['#6a1b9a', '#1565c0', '#2e7d32', '#ef6c00', '#c62828', '#00838f', '#5d4037', '#424242']
              : '#6a1b9a',
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: kind === 'pie' },
            tooltip: {
              callbacks: {
                label: function (ctx) {
                  if (valueCol.type === 'currency') return fmtCurrency(ctx.raw);
                  return fmtNumber(ctx.raw);
                }
              }
            }
          },
          scales: kind === 'bar' ? {
            y: {
              beginAtZero: true,
              ticks: {
                callback: function (v) {
                  if (valueCol.type === 'currency') return fmtCurrency(v);
                  return fmtNumber(v);
                }
              }
            }
          } : {}
        }
      });
    }, 20);
    // Return placeholder div + the table below as backup reading.
    return '<div class="fk-ai-chart-wrap"><canvas id="' + id + '"></canvas></div>' + renderTable(columns, rows);
  }

  // ---------- append a message block ----------
  function appendQuestion(text) {
    $body.append('<div class="fk-ai-msg-q">' + escHtml(text) + '</div>');
    $body.scrollTop($body[0].scrollHeight);
  }
  function appendLoading() {
    var $el = $('<div class="fk-ai-msg-a"><div class="fk-ai-state fk-ai-state-loading"><span class="fk-ai-spinner"></span>Thinking…</div></div>');
    $body.append($el); $body.scrollTop($body[0].scrollHeight);
    return $el;
  }
  function renderAnswer($target, resp) {
    // The free-form path and chit-chat replies carry a conversational `answer`.
    var answerHtml = resp.answer ? '<div class="fk-ai-answer">' + escHtml(resp.answer) + '</div>' : '';

    // Pure chat reply (greeting / off-topic) — just the sentence, no table.
    if (resp.route === 'chat') {
      $target.html(answerHtml || '<div class="fk-ai-answer">How can I help with your Gajra data?</div>');
      return;
    }

    // Meta chip: template id (template path) or a generated title (free-form).
    var meta = '<div class="fk-ai-msg-meta">';
    if (resp.template_id) meta += '<span class="fk-ai-msg-template">' + escHtml(resp.template_id) + '</span>';
    else if (resp.title)  meta += '<span class="fk-ai-msg-template">' + escHtml(resp.title) + '</span>';
    if (resp.meta && resp.meta.ai_elapsed_ms) meta += '<span>' + resp.meta.ai_elapsed_ms + ' ms</span>';
    meta += '</div>';

    // Legacy safety net — controller no longer returns these routes, but if an
    // older response shape arrives, show the answer (or a soft hint).
    if (resp.route === 'fallback' || resp.route === 'no_match') {
      $target.html(answerHtml ||
        '<div class="fk-ai-state fk-ai-state-fallback">' +
        escHtml(resp.message || resp.reason || 'Try rephrasing, or one of the starter questions.') + '</div>');
      return;
    }

    // No rows: lead with the conversational answer if we have one.
    if (!resp.rows || resp.rows.length === 0) {
      if (answerHtml) { $target.html(answerHtml); return; }
      $target.html(meta +
                   '<div class="fk-ai-state fk-ai-state-empty">📭 No rows for this query.<br>' +
                   '<small>Tip: order data is richest in FY 2025–26, scan data in FY 2024–25. ' +
                   'Try "last fy" or a specific month.</small></div>');
      return;
    }

    // Rows present: answer (if any) on top, then the result count + chart/table.
    var body;
    if (resp.chart === 'bar' || resp.chart === 'pie') {
      body = renderChart(resp.columns, resp.rows, resp.chart);
    } else {
      body = renderTable(resp.columns, resp.rows);
    }
    var count = '<div class="fk-ai-resultcount"><strong>' + resp.rows.length +
                ' result' + (resp.rows.length === 1 ? '' : 's') + '</strong></div>';
    $target.html(meta + answerHtml + count + body);
  }

  // ---------- send a question ----------
  function send(q) {
    q = $.trim(q || $input.val());
    if (!q) return;
    appendQuestion(q);
    $input.val(''); $send.prop('disabled', true);
    var $spot = appendLoading();

    $.ajax({
      url: '{{ route("ai.query") }}',
      method: 'POST',
      contentType: 'application/json',
      data: JSON.stringify({ question: q }),
      headers: { 'X-CSRF-TOKEN': CSRF },
      timeout: 30000,
    }).done(function (resp) {
      $spot.html('');
      renderAnswer($spot, resp);
    }).fail(function (xhr) {
      var msg = 'Network / server error.';
      try { msg = (xhr.responseJSON && xhr.responseJSON.error) || xhr.statusText || msg; } catch (e) {}
      $spot.html('<div class="fk-ai-state fk-ai-state-error"><strong>Error.</strong> ' + escHtml(msg) + '</div>');
    }).always(function () {
      $send.prop('disabled', false);
      $body.scrollTop($body[0].scrollHeight);
    });
  }

  // ---------- bindings ----------
  $launcher.on('click', open);
  $('#fkAiClose').on('click', close);
  $send.on('click', function () { send(); });

  // Expand/compact toggle. Chart.js needs to be told to re-measure its canvas
  // after the container changes size — the easiest way is to fire a 'resize'
  // event once the CSS transition has finished (~250ms).
  $('#fkAiExpand').on('click', function () {
    $panel.toggleClass('fk-ai-expanded');
    setTimeout(function () { window.dispatchEvent(new Event('resize')); }, 280);
  });
  $input.on('keydown', function (e) {
    if (e.which === 13) { e.preventDefault(); send(); }
    if (e.which === 27) close();
  });
  $(document).on('keydown', function (e) {
    // Ctrl/Cmd+K opens the panel
    if ((e.ctrlKey || e.metaKey) && e.which === 75) {
      e.preventDefault();
      if ($panel.hasClass('fk-ai-open')) close(); else open();
    }
  });
  // Chip clicks
  $(document).on('click', '.fk-ai-chip', function () {
    send($(this).data('q'));
  });
})();
</script>
