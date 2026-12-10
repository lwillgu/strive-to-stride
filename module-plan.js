// Plan tab on the module endpoints. Shown when localStorage 'sts-module-plan' is '1'.
// Reads: moduleFetch('plan', { date }) and moduleFetch('settings'); LMS section uses the existing week view.
// Writes: modules-api.php. Titles are encrypted in the browser before they are sent.
(function () {
  const DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

  async function mpWrite(body) {
    const result = await fetch('/modules-api.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...body, _mutation_id: crypto.randomUUID() }) }).then(handle);
    if (typeof applyModuleMutation === 'function') await applyModuleMutation(body, result);
    return result;
  }
  async function mpDo(body, message) {
    try {
      const result = await mpWrite(body);
      toast(message || 'Saved.');
      markSaved();
      return result;
    } catch (error) {
      toast(error.message || 'That change could not be saved.');
      return null;
    }
  }

  const money = cents => (cents < 0 ? '-' : '') + '$' + (Math.abs(cents) / 100).toFixed(2);
  const dollarsToCents = text => {
    const n = Math.round(Number(String(text).replace(/[$,]/g, '')) * 100);
    return Number.isFinite(n) && n >= 0 ? n : null;
  };
  const pts = n => `${n} pt${n === 1 ? '' : 's'}`;
  const optInt = text => (String(text).trim() === '' ? null : Math.round(Number(text)));
  function autoPoints(title, rules, moduleId) {
    const lower = title.toLowerCase();
    let hit = null, longest = -1;
    for (const rule of rules) {
      const pattern = String(rule.pattern || '').toLowerCase();
      if (Number(rule.module_id) !== Number(moduleId) || !pattern || !lower.includes(pattern) || pattern.length <= longest) continue;
      hit = rule; longest = pattern.length;
    }
    return hit ? hit.points : null;
  }

  const mpButton = (text, onclick, cls = '') => el('button', { type: 'button', text, class: cls, onclick });
  const mpText = (value, label, max = 255, placeholder = '') => {
    const input = el('input', { 'aria-label': label, maxlength: max, autocomplete: 'off', placeholder });
    input.value = value ?? '';
    return input;
  };
  const mpNumber = (value, label, min = 0, max = 100) => {
    const input = el('input', { type: 'number', inputmode: 'numeric', min, max, 'aria-label': label });
    input.value = value ?? '';
    return input;
  };
  const mpSelect = (options, value, label) => {
    const select = el('select', { 'aria-label': label }, options.map(o => el('option', { value: o.value, text: o.text })));
    select.value = value ?? '';
    return select;
  };

  function cachePlan(plan) {
    const key = new URLSearchParams({ view: 'plan', date: S.date }).toString();
    moduleViewCache.set(key, JSON.stringify(plan));
    storeOfflineView(`modules:${key}`, plan).catch(() => {});
  }
  function refreshWeekProgress(plan, settings) {
    const current = document.querySelector('.week-progress');
    if (current) current.replaceWith(mpProgress(plan, settings));
  }
  function recalculateModulePlanned(plan, mod) {
    mod.week_planned = plan.series.filter(item => Number(item.module_id) === Number(mod.id))
      .reduce((sum, item) => sum + Number(item.points_effective || 0) * Number(item.occurrences_week || 0), 0)
      + (plan.singles || []).filter(item => Number(item.module_id) === Number(mod.id))
        .reduce((sum, item) => sum + Number(item.points_effective || 0), 0);
  }
  const mpDate = (value, label) => {
    const input = el('input', { type: 'date', 'aria-label': label });
    input.value = value ?? '';
    return input;
  };

  function cachePlan(plan) {
    const key = new URLSearchParams({ view: 'plan', date: S.date }).toString();
    moduleViewCache.set(key, JSON.stringify(plan));
    storeOfflineView(`modules:${key}`, plan).catch(() => {});
  }
  function refreshWeekProgress(plan, settings) {
    const old = document.querySelector('.week-progress');
    if (old) old.replaceWith(mpProgress(plan, settings));
  }
  function recalcModulePlanned(plan, moduleId) {
    const module = plan.tasks_modules.find(item => Number(item.id) === Number(moduleId));
    if (!module) return;
    module.week_planned = plan.series.filter(item => Number(item.module_id) === Number(moduleId))
      .reduce((sum, item) => sum + Number(item.points_effective || 0) * Number(item.occurrences_week || 0), 0)
      + (plan.singles || []).filter(item => Number(item.module_id) === Number(moduleId))
        .reduce((sum, item) => sum + Number(item.points_effective || 0), 0);
  }

  // Words for a repeat rule, shown on each series.
  function ruleText(rule, due) {
    if (!rule) return 'Does not repeat';
    if (rule.type === 'every_n_days') return `Every ${rule.n} day${rule.n === 1 ? '' : 's'}${due ? ` from ${due}` : ''}`;
    if (rule.type === 'weekdays') return rule.days.map(d => DAY_NAMES[d]).join(', ');
    if (rule.type === 'monthly') return `Monthly on day ${rule.day} (last day in shorter months)`;
    return 'Repeats';
  }

  // Repeat editor: returns a node and read(), which gives { repeat_rule, due_date } or throws.
  function mpRuleEditor(rule, due) {
    const type = mpSelect([{ value: 'none', text: 'Does not repeat' }, { value: 'every_n_days', text: 'Every N days' },
      { value: 'weekdays', text: 'Specific weekdays' }, { value: 'monthly', text: 'Monthly' }], rule ? rule.type : 'none', 'Repeat');
    const every = mpNumber(rule && rule.type === 'every_n_days' ? rule.n : 7, 'Every how many days', 1, 366);
    const boxes = [0, 1, 2, 3, 4, 5, 6].map(d => {
      const box = el('input', { type: 'checkbox', 'aria-label': DAY_NAMES[d] });
      box.checked = !!(rule && rule.type === 'weekdays' && rule.days.includes(d));
      return { d, box };
    });
    const monthDay = mpNumber(rule && rule.type === 'monthly' ? rule.day : 1, 'Day of month', 1, 31);
    const start = mpDate(due, 'Starts on');
    const everyWrap = el('div', { class: 'rule-part' }, el('label', {}, 'Every ', every, ' days'));
    const daysWrap = el('div', { class: 'rule-part' }, boxes.map(x => el('label', { class: 'day-check' }, x.box, ` ${DAY_NAMES[x.d]} `)));
    const monthWrap = el('div', { class: 'rule-part' }, el('label', {}, 'On day ', monthDay));
    const show = () => {
      everyWrap.hidden = type.value !== 'every_n_days';
      daysWrap.hidden = type.value !== 'weekdays';
      monthWrap.hidden = type.value !== 'monthly';
    };
    type.onchange = show;
    show();
    const node = el('div', { class: 'rule-editor' }, el('label', {}, 'Repeat ', type), everyWrap, daysWrap, monthWrap,
      el('label', {}, 'Starts on ', start));
    function read() {
      const t = type.value;
      const dueDate = start.value || null;
      if (t === 'none') return { repeat_rule: null, due_date: dueDate };
      if (!dueDate) throw new Error('Choose the start date.');
      if (t === 'every_n_days') return { repeat_rule: { type: 'every_n_days', n: Number(every.value) }, due_date: dueDate };
      if (t === 'weekdays') {
        const chosen = boxes.filter(x => x.box.checked).map(x => x.d);
        if (!chosen.length) throw new Error('Pick at least one weekday.');
        return { repeat_rule: { type: 'weekdays', days: chosen }, due_date: dueDate };
      }
      return { repeat_rule: { type: 'monthly', day: Number(monthDay.value) }, due_date: dueDate };
    }
    return { node, read };
  }

  // A repeating task in the old list style: shows its rule, with Edit and remove.
  function mpSeries(s, mod, rules, canReorder, onRemove = null, onUpdate = null, plan = null) {
    const li = el('li', {});
    li.dataset.seriesId = String(s.id);
    if (canReorder) li.dataset.taskId = String(s.id);
    const show = () => li.replaceChildren(
      ...(canReorder ? [window.moduleReorder.dragHandle(s.title)] : []),
      el('div', { class: 'body' },
        el('div', { class: 'title', text: s.title }),
        el('div', { class: 'meta', text: `${ruleText(s.rule, s.due_date)} · ${s.occurrences_week} this week${s.points_effective != null ? ` · ${pts(s.points_effective)} each` : ''}` })),
      el('button', { class: 'link', type: 'button', text: 'Edit', 'aria-label': `Edit ${s.title}`, onclick: () => edit() }),
      el('button', { class: 'del', type: 'button', text: '×', 'aria-label': `Remove ${s.title}`,
        onclick: () => {
          if (!confirm(`Remove “${s.title}” and all its future repeats?`)) return;
          try {
            if (s._pendingMutationId) cancelQueuedTaskMutation(s._pendingMutationId, s.id);
            else queueTaskMutation('/modules-api.php', { action: 'task_remove', id: s.id });
            onRemove?.(s, li);
          } catch (error) { toast(error.message || 'Task could not be removed.'); }
        } }));
    const edit = () => {
      const title = mpText(s.title, 'Task title');
      const points = mpNumber(s.points ?? '', 'Points');
      const rule = mpRuleEditor(s.rule, s.due_date);
      li.replaceChildren(
        el('div', { class: 'row-form' }, title, points),
        rule.node,
        el('div', { class: 'row-form' },
          el('button', { class: 'primary', type: 'button', text: 'Save', onclick: async () => {
            const t = title.value.trim();
            if (!t) return toast('Give the task a title.');
            let picked;
            try { picked = rule.read(); } catch (e) { return toast(e.message); }
            const manual = optInt(points.value);
            const automatic = manual === null && mod.points_enabled ? autoPoints(t, rules, mod.id) : null;
            const pointValue = manual ?? automatic;
            const next = { ...s, title: t, points: pointValue, points_source: manual !== null ? 'manual' : automatic !== null ? 'rule' : null,
              points_effective: mod.points_enabled ? (pointValue ?? Number(mod.points_default || 0)) : null,
              due_date: picked.due_date, rule: picked.repeat_rule,
              occurrences_week: countOccurrences(picked.repeat_rule, picked.due_date, plan?.week_start || S.date) };
            const old = { ...s };
            Object.assign(s, next);
            onUpdate?.(s);
            show();
            const result = await mpDo({ action: 'task_update', id: s.id, title: await encryptText(t), points: pointValue,
              points_source: next.points_source, due_date: picked.due_date, repeat_rule: picked.repeat_rule }, 'Series saved.');
            if (!result) {
              Object.assign(s, old);
              onUpdate?.(s);
              show();
            }
          } }),
          el('button', { class: 'link', type: 'button', text: 'Cancel', onclick: () => show() })));
    };
    show();
    return li;
  }

  // Adds a repeating task to a tasks module.
  function mpAddSeries(mod, rules, date, onAdd) {
    const title = mpText('', 'Task title', 255, 'New repeating task');
    const points = mpNumber('', 'Points');
    const previewPoints = () => {
      const suggested = mod.points_enabled && points.value === '' ? autoPoints(title.value, rules, mod.id) : null;
      points.placeholder = suggested == null ? 'Points' : `auto ${suggested}`;
      points.setAttribute('aria-label', suggested == null ? 'Points' : `Points; automatic ${suggested}`);
    };
    title.addEventListener('input', previewPoints);
    points.addEventListener('input', previewPoints);
    previewPoints();
    const rule = mpRuleEditor(null, date);
    return inlinePanel('＋ Add repeating task', [
      el('div', { class: 'row-form' }, title, points),
      rule.node,
      el('div', { class: 'row-form' }, mpButton('Add', async () => {
        const t = title.value.trim();
        if (!t) return toast('Give the task a title.');
        let picked;
        try { picked = rule.read(); } catch (e) { return toast(e.message); }
        if (picked.repeat_rule === null) return toast('Choose how it repeats, or add a one-time task instead.');
        const manual = optInt(points.value);
        const auto = manual === null && mod.points_enabled ? autoPoints(t, rules, mod.id) : null;
        const value = manual ?? auto;
        try {
          const localId = -Date.now();
          const mutationId = queueTaskMutation('/modules-api.php', { action: 'task_create', module_id: mod.id,
            title: await encryptText(t), points: value, local_task_id: localId,
            points_source: manual !== null ? 'manual' : auto !== null ? 'rule' : null,
            due_date: picked.due_date, repeat_rule: picked.repeat_rule });
          onAdd?.({ id: localId, module_id: Number(mod.id), title: t, notes: null, points: value,
            points_effective: value, due_date: picked.due_date, rule: picked.repeat_rule,
            occurrences_week: countOccurrences(picked.repeat_rule, picked.due_date, date), _pendingMutationId: mutationId });
          title.value = ''; points.value = ''; previewPoints();
        } catch (error) { toast(error.message || 'Task could not be queued.'); }
      }, 'primary'))], { className: 'add-series', buttonClass: 'plus', closeLabel: 'Close task form' });
  }

  function countOccurrences(rule, due, weekStart) {
    if (!rule) return due >= weekStart && due <= new Date(Date.parse(`${weekStart}T00:00:00Z`) + 6 * 86400000).toISOString().slice(0, 10) ? 1 : 0;
    let count = 0;
    for (let i = 0; i < 7; i++) {
      const day = new Date(Date.parse(`${weekStart}T00:00:00Z`) + i * 86400000).toISOString().slice(0, 10);
      if (day < due) continue;
      if (rule.type === 'every_n_days' && Math.floor((Date.parse(`${day}T00:00:00Z`) - Date.parse(`${due}T00:00:00Z`)) / 86400000) % Number(rule.n) === 0) count++;
      else if (rule.type === 'weekdays' && rule.days.includes(new Date(`${day}T00:00:00Z`).getUTCDay())) count++;
      else if (rule.type === 'monthly' && Number(day.slice(8, 10)) === Number(rule.day)) count++;
    }
    return count;
  }
  function occursOn(rule, due, day) {
    if (day < due) return false;
    if (!rule) return day === due;
    if (rule.type === 'weekdays') return rule.days.includes(new Date(`${day}T00:00:00Z`).getUTCDay());
    if (rule.type === 'monthly') return Number(day.slice(8, 10)) === Number(rule.day);
    return Math.floor((Date.parse(`${day}T00:00:00Z`) - Date.parse(`${due}T00:00:00Z`)) / 86400000) % Number(rule.n) === 0;
  }

  function syncSeriesDayCaches(plan, item, remove = false) {
    for (const [key, text] of moduleViewCache) {
      const query = new URLSearchParams(key);
      if (query.get('view') !== 'day') continue;
      const date = query.get('date');
      if (date < plan.week_start || date > plan.week_end) continue;
      const cached = JSON.parse(text);
      if (remove) cached.tasks = (cached.tasks || []).filter(task => Number(task.task_id) !== Number(item.id));
      else if (!occursOn(item.rule, item.due_date, date)) {
        cached.tasks = (cached.tasks || []).filter(task => Number(task.task_id) !== Number(item.id));
      } else {
        const existing = (cached.tasks || []).find(task => Number(task.task_id) === Number(item.id));
        if (existing) {
          Object.assign(existing, { title: item.title, notes: item.notes, due_date: item.due_date,
            repeats: true, points_possible: item.points_effective, points: item.points_effective,
            points_source: item.points_source,
            repeat_rule: item.rule, occurrence_date: date });
        } else {
        const moduleTasks = (cached.tasks || []).filter(task => Number(task.module_id) === Number(item.module_id));
        const topOrder = moduleTasks.reduce((min, task) => Math.min(min, Number(task.sort_order ?? Number.MAX_SAFE_INTEGER)), 0) - 1;
        cached.tasks = [{ task_id: item.id, module_id: item.module_id, title: item.title,
          notes: item.notes, repeats: true, due_date: item.due_date, points_possible: item.points_effective,
          repeat_rule: item.rule, occurrence_date: date, done: false, carried: false, points_awarded: null, sort_order: topOrder,
          _pendingMutationId: item._pendingMutationId }, ...(cached.tasks || [])];
        }
      }
      for (const module of cached.modules || []) {
        if (module.type !== 'tasks') continue;
        const rows = (cached.tasks || []).filter(task => Number(task.module_id) === Number(module.id));
        module.day_possible = rows.reduce((sum, task) => sum + Number(task.points_possible || 0), 0);
        module.day_done = rows.reduce((sum, task) => sum + (task.done
          ? Number(task.points_awarded ?? task.points_possible ?? 0) : 0), 0);
      }
      for (const group of cached.point_groups || []) {
        const modules = (cached.modules || []).filter(module => module.type === 'tasks'
          && Number(module.point_group_id) === Number(group.id) && module.points_enabled);
        group.day_done = modules.reduce((sum, module) => sum + Number(module.day_done || 0), 0);
        group.day_possible = modules.reduce((sum, module) => sum + Number(module.day_possible || 0), 0);
      }
      moduleViewCache.set(key, JSON.stringify(cached));
      storeOfflineView(`modules:${key}`, cached).catch(() => {});
    }
  }

  // One tasks module: its weekly points goal and its repeating tasks. One-time tasks are added on Day.
  function mpTasksModule(mod, plan, rules, settings) {
    const goal = mpNumber(mod.week_goal ?? '', 'Weekly points goal', 0, 10000);
    const summary = el('p', { class: 'muted', text: mod.points_enabled ? `${pts(mod.week_done)} done · ${pts(mod.week_planned)} planned` : 'Points off for this module' });
    const pointsRow = mod.points_enabled ? el('div', { class: 'row-form' }, el('label', {}, 'Weekly points goal ', goal),
      mpButton('Save goal', async () => {
        const value = optInt(goal.value);
        if (goal.value.trim() !== '' && (!Number.isInteger(value) || value < 0 || value > 10000)) return toast('Enter a whole number from 0 to 10000.');
        const previous = mod.week_goal;
        mod.week_goal = value;
        cachePlan(plan);
        refreshWeekProgress(plan, settings);
        const result = await mpDo({ action: 'points_goal_set', module_id: mod.id, week_start: plan.week_start,
          points_goal: value }, 'Weekly goal saved.');
        if (!result) { mod.week_goal = previous; cachePlan(plan); refreshWeekProgress(plan, settings); }
      }, 'link')) : null;
    if (mod.dates_enabled === false) {
      return el('section', { class: 'module-detail-card tasks-plan module-kind-tasks' }, el('h2', { text: mod.name }),
        el('p', { class: 'muted', text: 'A list with no dates or repeats. Add and check items on Day.' }), pointsRow);
    }
    const series = plan.series.filter(s => s.module_id === mod.id);
    const R = window.moduleReorder;
    const canReorder = !!R && R.reorderOn(mod.id);
    const list = el('ul', { class: 'list task-reorder-list' });
    const updateSeriesCache = () => {
      recalculateModulePlanned(plan, mod);
      summary.textContent = mod.points_enabled ? `${pts(mod.week_done)} done · ${pts(mod.week_planned)} planned` : 'Points off for this module';
      cachePlan(plan);
      refreshWeekProgress(plan, settings);
    };
    const removeSeries = item => {
      plan.series = plan.series.filter(x => Number(x.id) !== Number(item.id));
      updateSeriesCache();
      syncSeriesDayCaches(plan, item, true);
      const row = [...list.children].find(child => Number(child.dataset.seriesId) === Number(item.id));
      row?.remove();
      if (!list.children.length) list.append(el('li', { class: 'muted', text: 'No repeating tasks yet.' }));
    };
    const updateSeries = item => {
      updateSeriesCache();
      syncSeriesDayCaches(plan, item);
    };
    for (const item of series) list.append(mpSeries(item, mod, rules, canReorder, removeSeries, updateSeries, plan));
    if (!series.length) list.append(el('li', { class: 'muted', text: 'No repeating tasks yet.' }));
    if (canReorder && series.length) {
      R.enable(list, ids => mpDo({ action: 'task_reorder', module_id: mod.id, ids }, 'Order saved'));
    }
    return el('section', { class: 'module-detail-card tasks-plan module-kind-tasks' },
      el('div', { class: 'task-section-heading' }, el('h2', { text: mod.name }), R ? R.reorderSwitch(mod.id, () => render()) : null),
      summary,
      pointsRow,
      el('h3', { text: 'Repeating tasks' }),
      mpAddSeries(mod, rules, plan.week_start, item => {
        plan.series.unshift(item);
        updateSeriesCache();
        syncSeriesDayCaches(plan, item);
        list.querySelector('.muted')?.remove();
        list.prepend(mpSeries(item, mod, rules, false, removeSeries, updateSeries, plan));
      }),
      list);
  }

  // Plan goals as a readable list; show the add form only when requested.
  function mpGoalsModule(mod, plan, categories) {
    const mine = categories.filter(c => c.module_id === mod.id);
    const goals = plan.goals.filter(g => g.module_id === mod.id);
    const categoryOptions = [{ value: '', text: 'No category' }, ...mine.map(c => ({ value: String(c.id), text: c.name }))];
    const date = S.date;
    const redrawGoals = change => {
      change();
      const key = new URLSearchParams({ view: 'plan', date }).toString();
      if (moduleViewCache.has(key)) moduleViewCache.set(key, JSON.stringify(plan));
      storeOfflineView(`modules:${key}`, plan).catch(() => {});
      syncGoalDayCache(plan.week_start, mod.id, plan.goals);
      if (S.view === 'week' && S.date === date) render();
      else if (S.view === 'day' && S.date >= plan.week_start && S.date <= plan.week_end) render();
    };
    const goalItem = g => {
      const li = el('li', {});
      const show = () => li.replaceChildren(
        el('div', { class: 'body' },
          el('div', { class: 'title', text: g.title }),
          el('div', { class: 'meta', text: `${g.week_count} of ${g.target_per_week} this week${g.checked_days?.length ? ` · ${g.checked_days.map(fmtWeekday).join(', ')}` : ''}` })),
        el('button', { class: 'link', type: 'button', text: 'Edit', 'aria-label': `Edit ${g.title}`, onclick: () => edit() }),
        el('button', { class: 'del', type: 'button', text: '×', 'aria-label': `Remove ${g.title} from this week`,
          onclick: async () => {
            if (!confirm(`Remove “${g.title}” from this week? It stays available for other weeks.`)) return;
            if (await mpDo({ action: 'goal_week_remove', goal_id: g.id, week_start: plan.week_start }, 'Goal removed from this week.')) {
              redrawGoals(() => { plan.goals = plan.goals.filter(item => item.id !== g.id); });
            }
          } }));
      const edit = () => {
        const title = mpText(g.title, 'Goal title');
        const target = mpSelect([1, 2, 3, 4, 5, 6, 7].map(n => ({ value: String(n), text: `${n} a week` })), String(g.target_per_week), 'Target');
        const cat = mpSelect(categoryOptions, g.category_id == null ? '' : String(g.category_id), 'Category');
        li.replaceChildren(el('div', { class: 'goal-edit-form' },
          el('label', { class: 'field' }, 'Goal', title),
          el('label', { class: 'field' }, 'Category', cat),
          el('label', { class: 'field' }, 'Times this week', target),
          el('button', { class: 'primary', type: 'button', text: 'Save', onclick: async () => {
            const t = title.value.trim();
            if (!t) return toast('Give the goal a title.');
            const categoryId = cat.value === '' ? null : Number(cat.value);
            try {
              const encrypted = await encryptText(t);
              if (await mpDo({ action: 'goal_update', id: g.id, title: encrypted, target_per_week: Number(target.value),
                category_id: categoryId }, 'Goal saved.')) {
                redrawGoals(() => Object.assign(g, { title: t, category_id: categoryId,
                  category: mine.find(c => c.id === categoryId)?.name || null, target_per_week: Number(target.value) }));
              }
            } catch (error) { toast(error.message || 'The goal could not be saved.'); }
          } }),
          el('button', { class: 'link', type: 'button', text: 'Cancel', onclick: () => show() })));
        title.focus();
      };
      show();
      return li;
    };
    const groups = new Map([...mine.map(c => [c.id, { name: c.name, items: [] }]), [null, { name: 'Other goals', items: [] }]]);
    for (const g of goals) {
      (groups.get(g.category_id) || groups.get(null)).items.push(g);
    }
    const newTitle = mpText('', 'New goal', 255, 'Goal title');
    const newTarget = mpSelect([1, 2, 3, 4, 5, 6, 7].map(n => ({ value: String(n), text: `${n} a week` })), '3', 'Target');
    const newCat = mpSelect(categoryOptions, '', 'Category');
    return el('section', { class: 'module-detail-card goals-plan module-kind-goals' },
      el('div', { class: 'md-head' }, el('h2', { text: mod.name }),
        goals.length ? el('span', { class: 'muted', text: plural(goals.length, 'goal') }) : null),
      goals.length
        ? [...groups.values()].filter(group => group.items.length).map(group => el('div', { class: 'goal-group' },
          el('h3', { text: group.name }), el('ul', { class: 'list' }, group.items.map(goalItem))))
        : el('p', { class: 'muted', text: 'No goals planned for this week yet.' }),
      inlinePanel('＋ Add goal', el('form', { class: 'goal-plan-form', onsubmit: async event => {
        event.preventDefault();
        const title = newTitle.value.trim();
        if (!title) return toast('Give the goal a title.');
        const categoryId = newCat.value === '' ? null : Number(newCat.value);
        try {
          const encrypted = await encryptText(title);
          const result = await mpDo({ action: 'goal_create', module_id: mod.id, title: encrypted,
            target_per_week: Number(newTarget.value), category_id: categoryId, week_start: plan.week_start }, 'Goal added.');
          if (result?.id) redrawGoals(() => plan.goals.push({ id: Number(result.id), module_id: mod.id,
            title, target_per_week: Number(newTarget.value), category_id: categoryId,
            category: mine.find(c => c.id === categoryId)?.name || null, week_count: 0, checked_days: [] }));
        } catch (error) { toast(error.message || 'The goal could not be added.'); }
      } }, el('label', { class: 'field' }, 'Goal', newTitle),
      el('div', { class: 'goal-form-options' },
        el('label', { class: 'field' }, 'Category', newCat),
        el('label', { class: 'field' }, 'Times this week', newTarget)),
      el('button', { class: 'primary', text: 'Add goal' })),
      { className: 'add-goal', buttonClass: 'plus', closeLabel: 'Close goal form' }),
      el('button', { class: 'link goal-copy', type: 'button', text: 'Copy last week’s goals', onclick: async () => {
          const [y, mo, d] = plan.week_start.split('-').map(Number);
          const from = new Date(Date.UTC(y, mo - 1, d - 7)).toISOString().slice(0, 10);
          const result = await mpDo({ action: 'goal_week_copy', module_id: mod.id,
            from_week: from, to_week: plan.week_start }, 'Goals copied.');
          if (!result) return;
          if (!result.copied) toast('No new goals to copy from last week.');
          if (Array.isArray(result.goals)) {
            try {
              const copied = await decryptModuleText(result.goals);
              redrawGoals(() => { plan.goals = plan.goals.filter(g => g.module_id !== mod.id).concat(copied); });
            } catch (error) { toast(error.message || 'Goals copied; they will appear at the next sync.'); }
          }
        } }));
  }

  // A budget's amount for the period this week falls in.
  function mpBudget(b, plan, settings) {
    const amount = mpText(b.amount_cents == null ? '' : (b.amount_cents / 100).toFixed(2), 'Amount in dollars', 12, '$');
    const statusText = () => b.amount_cents == null
      ? `${money(b.spent_cents)} spent · no amount set`
      : `${money(b.spent_cents)} of ${money(b.amount_cents)} · ${money(b.remaining_cents)} left`;
    const status = el('p', { class: 'muted', text: statusText() });
    const saveAmount = async value => {
      const oldAmount = b.amount_cents, oldRemaining = b.remaining_cents;
      b.amount_cents = value;
      b.remaining_cents = value == null ? null : Number(value) - Number(b.spent_cents || 0);
      status.textContent = statusText();
      cachePlan(plan);
      refreshWeekProgress(plan, settings);
      const result = await mpDo({ action: 'budget_period_set', budget_id: b.id,
        period_start: b.period_start, amount_cents: value }, value == null ? 'Amount cleared.' : 'Amount saved.');
      if (!result) {
        b.amount_cents = oldAmount; b.remaining_cents = oldRemaining;
        amount.value = oldAmount == null ? '' : (oldAmount / 100).toFixed(2);
        status.textContent = statusText(); cachePlan(plan); refreshWeekProgress(plan, settings);
      }
    };
    return el('section', { class: 'module-detail-card budget-plan module-kind-budget' },
      el('div', { class: 'md-head' }, el('h2', { text: b.name }),
        el('span', { class: 'muted', text: `${b.period === 'monthly' ? 'Monthly' : 'Weekly'} · ${b.period_start} to ${b.period_end}` })),
      status,
      el('div', { class: 'row-form' }, amount,
        mpButton('Save amount', async () => {
          const cents = dollarsToCents(amount.value);
          if (cents === null) return toast('Enter an amount like 150 or 150.50.');
          return saveAmount(cents);
        }, 'primary'),
        mpButton('Clear', () => { amount.value = ''; return saveAmount(null); })));
  }

  function mpProgressItem(label, description, value, max) {
    return el('div', { class: 'week-progress-item' },
      el('div', { class: 'week-progress-label' }, el('strong', { text: label }), el('span', { text: description })),
      el('progress', { max: Math.max(max, 1), value: Math.max(0, Math.min(value, max)), 'aria-label': `${label}: ${description}` }));
  }
  // Weekly report: points are kept separate by the user's configured point groups.
  function mpProgress(plan, settings) {
    const checks = plan.goals.reduce((n, g) => n + g.week_count, 0);
    const checkTarget = plan.goals.reduce((n, g) => n + g.target_per_week, 0);
    const items = (settings.point_groups || []).map(group => {
      const modules = plan.tasks_modules.filter(m => m.points_enabled && Number(m.point_group_id) === Number(group.id));
      const goalTarget = modules.reduce((n, m) => n + (m.week_goal || 0), 0);
      const plannedTarget = modules.reduce((n, m) => n + (m.week_planned || 0), 0);
      const hasGoal = modules.some(m => m.week_goal != null);
      const target = hasGoal ? goalTarget : plannedTarget;
      const done = modules.reduce((n, m) => n + m.week_done, 0);
      return mpProgressItem(group.name, target ? `${done} of ${target} points completed` : `${done} points completed · no goal set`, done, target);
    });
    items.push(mpProgressItem('Goals', checkTarget ? `${checks} of ${checkTarget} check-ins this week` : 'No goals this week', checks, checkTarget));
    for (const b of plan.budgets) {
      if (b.amount_cents == null) continue;
      const over = b.spent_cents > b.amount_cents ? ` · ${money(b.spent_cents - b.amount_cents)} over` : '';
      items.push(mpProgressItem(`Spending: ${b.name}`, `${money(b.spent_cents)} of ${money(b.amount_cents)}${over}`, b.spent_cents, b.amount_cents));
    }
    return el('section', { class: 'week-progress', 'aria-label': 'Progress for this week' }, items);
  }

  window.renderModulePlanScreen = async function (epoch) {
    const date = S.date;
    let plan, settings, legacy = null;
    try {
      const legacyRead = accountSettings?.lms?.enabled ? get({ view: 'week', date, today: today() }).catch(() => null) : Promise.resolve(null);
      [plan, settings, legacy] = await Promise.all([moduleFetch('plan', { date }), moduleFetch('settings'), legacyRead]);
    } catch (error) {
      if (!renderIsCurrent(epoch, 'week')) return;
      replaceContent(viewHeading('Plan', date, () => shift(-7), () => shift(7), goToday),
        el('p', { class: 'muted', text: 'The Plan could not be loaded. Check your connection and try again.' }));
      return;
    }
    if (!renderIsCurrent(epoch, 'week') || S.date !== date) return;
    applyModuleDisplaySettings(settings);
    // LMS assignments still come from the existing week view.
    if (!renderIsCurrent(epoch, 'week') || S.date !== date) return;
    const layoutFor = (key, moduleSettings = null) => (moduleLayout('plan', key, moduleSettings) === 'list' ? 'list' : 'card');
    const rules = settings.task_rules || [];
    const range = `${fmtShort(plan.week_start)} – ${fmtShort(plan.week_end)}`;
    // One entry per active module, in module order. Cards open full-screen; lists stay inline.
    const entries = [];
    for (const m of settings.modules.filter(x => x.active)) {
      const key = `mod-${m.id}`;
      const layout = layoutFor(key, m.settings);
      let nodes = [];
      let summary = '';
      if (m.type === 'tasks') {
        const t = plan.tasks_modules.find(x => x.id === m.id);
        if (!t) continue;
        t.dates_enabled = m.settings.dates_enabled !== false;
        nodes = [mpTasksModule(t, plan, rules, settings)];
        summary = t.points_enabled ? `${pts(t.week_done)} of ${pts(t.week_goal ?? t.week_planned)}` : `${plan.series.filter(x => x.module_id === m.id).length} repeating`;
      } else if (m.type === 'goals') {
        const g = plan.goal_modules.find(x => x.id === m.id);
        if (!g) continue;
        nodes = [mpGoalsModule(g, plan, settings.goal_categories)];
        const goals = plan.goals.filter(x => x.module_id === m.id);
        summary = `${goals.length} goal${goals.length === 1 ? '' : 's'} · ${goals.reduce((n, x) => n + x.week_count, 0)} check-ins this week`;
      } else if (m.type === 'budget') {
        const list = plan.budgets.filter(b => b.module_id === m.id);
        if (!list.length) continue;
        nodes = list.map(b => mpBudget(b, plan, settings));
        summary = list.map(b => `${b.name}: ${money(b.spent_cents)} spent`).join(' · ');
      } else {
        continue;
      }
      entries.push({ key, name: m.name, kind: m.type, layout, summary,
        description: 'Open to view and plan', nodes });
    }
    if (legacy && legacy.lms_enabled) {
      entries.push({ key: 'assignments', name: 'LMS assignments', layout: layoutFor('assignments'),
        kind: 'assignments', description: 'Open to review and update',
        summary: plural((legacy.lms_assignments || []).length, 'assignment'), nodes: [lmsPlanningSection(legacy)] });
    }
    for (const custom of plan.custom_modules || []) {
      const key = `cm-${custom.id}`;
      const complete = custom.items.filter(item => Number(item.completed_count) > 0).length;
      entries.push({ key, name: custom.name, kind: 'custom', layout: layoutFor(key),
        summary: `${complete} of ${custom.items.length} items complete`,
        description: 'Open to view and update', nodes: [simpleListSection(custom, 'plan', true)] });
    }
    const open = S.weekModule ? entries.find(e => e.key === S.weekModule) : null;
    if (open) {
      showModuleScreen('week', open.key, open.name, range, el('div', { class: 'module-stack plan-module-stack' }, open.nodes),
        () => dateNav(range, () => shift(-7), () => shift(7), goToday));
      return;
    }
    S.weekModule = null;
    const ordered = orderedModuleKeys(S.planModuleOrder, entries.map(e => e.key))
      .map(key => entries.find(e => e.key === key)).filter(Boolean);
    const pieces = ordered.map(e => {
      const kind = e.key === 'assignments' ? 'assignments'
        : settings.modules.find(m => `mod-${m.id}` === e.key)?.type || 'custom';
      if (e.layout === 'card') return moduleCard('week', e.key, e.name, e.summary,
        e.description || 'Open to view and plan', e.kind || kind);
      return el('section', { class: `preview-module preview-layout-list module-kind-${kind}`,
        'data-module-key': `week-${e.key}` }, e.nodes);
    });
    // Keep the weekly progress strip prominent, then show module cards as launchers.
    replaceContent(
      viewHeading('Plan', range, () => shift(-7), () => shift(7), goToday),
      mpProgress(plan, settings),
      el('div', { class: 'plan-preview-grid' }, pieces),
      entries.length ? null : el('p', { class: 'muted', text: 'No modules yet. Add some in Settings → Modules.' }));
  };
})();
