// Data tab on the module endpoints. Shown when localStorage 'sts-module-data' is '1'.
// Reads moduleFetch('data', { mode, date, from, to }). Nothing is written from this screen.
// Measures a module can show on Data, by type. Display/Layout lets you choose which ones show.
window.MODULE_DATA_MEASURES = {
  tasks: [['completed', 'Completed tasks'], ['scheduled', 'Scheduled tasks'], ['open', 'Open one-time tasks'], ['points', 'Points']],
  goals: [['checks', 'Check-ins bar'], ['goals', 'Each goal']],
  budget: [['spent', 'Spending per budget']],
  checkin: [['entries', 'Entries'], ['points', 'Points']],
};

(function () {
  const MODES = [['week', 'Week'], ['month', 'Month'], ['4weeks', '4 Weeks'], ['custom', 'Custom']];

  function readableRange(from, to) {
    if (from === to) return fmtShort(from);
    return `${fmtShort(from)} – ${fmtShort(to)}`;
  }

  const money = cents => (cents < 0 ? '-' : '') + '$' + (Math.abs(cents) / 100).toFixed(2);
  const pts = n => `${n} pt${n === 1 ? '' : 's'}`;
  const pct = (part, whole) => (whole > 0 ? Math.min(100, Math.round((part / whole) * 100)) : 0);

  // Moves the anchor date by one range: a day, a week, four weeks, a month, or the custom span.
  function shiftDate(date, mode, n, span) {
    const [y, m, d] = date.split('-').map(Number);
    if (mode === 'month') return new Date(Date.UTC(y, m - 1 + n, 1)).toISOString().slice(0, 10);
    const step = mode === 'week' ? 7 * n : mode === '4weeks' ? 28 * n : mode === 'custom' ? span * n : n;
    return new Date(Date.UTC(y, m - 1, d + step)).toISOString().slice(0, 10);
  }

  function bar(label, description, value, max) {
    return el('div', { class: 'week-progress-item' },
      el('div', { class: 'week-progress-label' }, el('strong', { text: label }), el('span', { text: description })),
      el('progress', { max: Math.max(max, 1), value: Math.max(0, Math.min(value, Math.max(max, 1))), 'aria-label': `${label}: ${description}` }));
  }

  function moduleSection(m) {
    const on = key => !Array.isArray(m.data_measures) || m.data_measures.includes(key);
    const children = [el('h2', { text: m.name })];
    if (m.type === 'tasks') {
      const parts = [];
      if (on('completed')) parts.push(`${m.completed} completed`);
      if (on('scheduled')) parts.push(`${m.scheduled} scheduled`);
      if (on('open')) parts.push(`${m.open} open`);
      if (parts.length) children.push(el('p', { class: 'muted', text: parts.join(' · ') }));
      if (on('points') && m.points_enabled) children.push(el('p', { class: 'muted', text: `${pts(m.done_points)} completed · ${pts(m.planned_points)} scheduled` }));
    } else if (m.type === 'goals') {
      if (on('checks')) children.push(el('p', { class: 'muted', text: `${m.checks} of ${m.target} check-ins` }));
      if (on('goals')) m.items.forEach(g => children.push(el('p', { class: 'muted', text: `${g.title}: ${g.checks} of ${g.target}` })));
    } else if (m.type === 'budget') {
      if (on('spent')) {
        m.items.forEach(b => children.push(el('p', { class: 'muted', text: b.target_cents == null
          ? `${b.name}: ${money(b.spent_cents)} spent · no budget goal set for this period`
          : `${b.name}: ${money(b.spent_cents)} spent · ${money(b.target_cents)} budget goal` })));
        if (!m.items.length) children.push(el('p', { class: 'muted', text: 'No budgets in this module.' }));
      }
    } else if (m.type === 'checkin') {
      if (on('entries')) children.push(el('p', { class: 'muted', text: `${m.entries} check-in${m.entries === 1 ? '' : 's'} in this range` }));
      if (on('points') && m.points_enabled) children.push(el('p', { class: 'muted', text: pts(m.done_points) }));
    }
    return el('section', { class: `module-detail-card data-module module-kind-${m.type}` }, children);
  }

  // Charts use the same drawing code as the old Data tab. Daily charts hide the goal line, as before.
  function chartRows(series, values, goals) {
    return series.labels.map((label, i) => ({ label, axis_label: series.axis_labels?.[i] || label, value: values[i], goal: goals ? goals[i] : null }));
  }
  function chartCard(title, summary, rows, metric, opts) {
    const saved = S.dataGroup;
    S.dataGroup = opts.daily ? 'week' : 'month';
    let svg;
    try {
      svg = lineChart(rows, metric, {
        metricName: opts.metricName, axisTitle: opts.axisTitle, idKey: opts.key,
        showGoal: opts.showGoal === true, goalLabel: opts.goalLabel,
      });
    } finally {
      S.dataGroup = saved;
    }
    const format = v => (metric === 'spending' ? money(v) : String(v));
    const hasGoal = rows.some(row => row.goal != null)
      && (opts.showGoal === true || (metric === 'points' && !opts.daily));
    const goalName = opts.goalLabel || (metric === 'points' ? 'Weekly goal' : 'Budget goal pace');
    const goalSwatch = metric === 'points' ? 'goal-swatch' : 'budget-goal-swatch';
    return el('section', { class: 'data-chart-card' },
      el('h2', { text: title }),
      el('p', { class: 'muted', text: summary }),
      metric === 'spending' || hasGoal ? el('div', { class: 'chart-legend' },
        metric === 'spending' ? el('span', { class: 'chart-legend-item' }, el('i', { class: 'chart-legend-swatch spending-swatch' }), 'Spending') : null,
        hasGoal ? el('span', { class: 'chart-legend-item' }, el('i', { class: `chart-legend-swatch ${goalSwatch}` }), goalName) : null) : null,
      el('div', { class: 'points-chart-scroll' }, svg),
      inlinePanel('View values', el('table', {},
        el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: 'Period' }), el('th', { scope: 'col', text: opts.valueLabel }),
          hasGoal ? el('th', { scope: 'col', text: goalName }) : null)),
        el('tbody', {}, rows.map(r => el('tr', {}, el('th', { scope: 'row', text: r.label }), el('td', { text: format(r.value) }),
          hasGoal ? el('td', { text: r.goal == null ? '—' : format(r.goal) }) : null)))),
        { className: 'chart-data-details', closeLabel: 'Hide values' }));
  }

  function summaryProgress(data) {
    const groups = data.point_groups || [];
    const goals = (data.modules || []).filter(m => m.type === 'goals');
    const budgets = (data.modules || []).filter(m => m.type === 'budget');
    const items = groups.map(g => bar(g.name, `${pts(g.done_points)} of ${pts(g.target_points || g.planned_points)} planned`, g.done_points, g.target_points || g.planned_points));
    const goalDone = goals.reduce((n, m) => n + m.checks, 0);
    const goalTarget = goals.reduce((n, m) => n + m.target, 0);
    if (goals.length) items.push(bar('Goals', `${goalDone} of ${goalTarget} check-ins`, goalDone, goalTarget));
    for (const m of budgets) for (const b of m.items || []) {
      if (b.target_cents == null) continue;
      items.push(bar(`Budget goal: ${b.name}`, `${money(b.spent_cents)} spent of ${money(b.target_cents)} goal`, b.spent_cents, b.target_cents));
    }
    return items.length ? el('section', { class: 'week-progress data-summary-progress', 'aria-label': 'Progress for this period' }, items) : null;
  }

  window.renderModuleDataScreen = async function (epoch) {
    const mode = S.dataMode === 'day' ? 'week' : (S.dataMode || 'week');
    if (S.dataMode === 'day') S.dataMode = 'week';
    const date = S.date;
    const params = { mode, date };
    if (mode === 'custom') { params.from = S.dataFrom || date; params.to = S.dataTo || date; }
    let data;
    try {
      data = await moduleFetch('data', params);
    } catch (error) {
      if (!renderIsCurrent(epoch, 'data')) return;
      replaceContent(viewHeading('Data', date, () => shift(-1), () => shift(1), goToday),
        el('p', { class: 'muted', text: 'The Data view could not be loaded. Check your connection and try again.' }));
      return;
    }
    if (!renderIsCurrent(epoch, 'data') || S.date !== date || (S.dataMode || 'week') !== mode) return;
    const span = (new Date(data.to) - new Date(data.from)) / 86400000 + 1;
    const range = readableRange(data.from, data.to);
    const go = n => { S.date = shiftDate(mode === '4weeks' ? date : data.from, mode, n, span); render(); };

    const modes = el('div', { class: 'chips data-range-options', role: 'group', 'aria-label': 'Range' }, MODES.map(([key, label]) => {
      const chip = el('button', { type: 'button', class: `chip${key === mode ? ' active' : ''}`, text: label, 'aria-pressed': String(key === mode) });
      chip.onclick = () => { S.dataMode = key; if (key === 'custom') { S.dataFrom = data.from; S.dataTo = data.to; } render(); };
      return chip;
    }));
    const customInputs = mode === 'custom' ? el('div', { class: 'row-form' },
      el('label', {}, 'From ', Object.assign(el('input', { type: 'date', 'aria-label': 'From' }), { value: data.from })),
      el('label', {}, 'To ', Object.assign(el('input', { type: 'date', 'aria-label': 'To' }), { value: data.to })),
      el('button', { type: 'button', class: 'primary', text: 'Show', onclick: () => {
        const from = document.querySelector('input[aria-label="From"]').value;
        const to = document.querySelector('input[aria-label="To"]').value;
        if (!from || !to || from > to) return toast('Choose a start date on or before the end date.');
        S.dataFrom = from; S.dataTo = to; S.date = from; render();
      } })) : null;

    const series = data.series;
    const daily = series.granularity === 'day';
    const charts = series.labels.length ? el('div', { class: 'data-charts' },
      chartCard('Task points over time', daily ? 'Points completed each day.' : 'Points completed each week, against the weekly goal.',
        chartRows(series, series.points, daily ? null : series.point_goal), 'points',
        { daily, metricName: 'completed task points', axisTitle: 'Points', valueLabel: 'Points completed', key: 'points' }),
      chartCard('Goal check-ins over time', daily ? 'Goals checked each day.' : 'Goal check-ins each week, against the weekly target.',
        chartRows(series, series.checks, daily ? null : series.check_goal), 'points',
        { daily, metricName: 'goal check-ins', axisTitle: 'Check-ins', valueLabel: 'Check-ins', key: 'checks' }),
      ...(series.budget_series || []).map((budget, index) => chartCard(`${budget.name} budget`,
        daily ? 'Spending each day compared with this budget’s goal pace.' : 'Spending each week compared with this budget’s goal pace.',
        chartRows(series, budget.spending, budget.goal), 'spending',
        { daily, showGoal: true, goalLabel: 'Budget goal pace', metricName: `${budget.name} spending`, axisTitle: 'Spending',
          valueLabel: 'Spending', key: `budget-${budget.id ?? index}` }))) : null;

    replaceContent(
      viewHeading('Data', range, () => go(-1), () => go(1), goToday),
      modes,
      customInputs,
      summaryProgress(data),
      charts,
      el('div', { class: 'module-stack data-module-stack' }, data.modules.map(moduleSection)),
      data.modules.length ? null : el('p', { class: 'muted', text: 'No modules yet. Add some in Settings.' }));
  };
})();
