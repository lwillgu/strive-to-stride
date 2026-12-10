// Day tab on the module endpoints. Shown when localStorage 'sts-module-day' is '1'.
// Add forms sit above their lists. Lists use the app's list style.
(function () {
  async function mdWrite(body) {
    return fetch('/modules-api.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...body, _mutation_id: crypto.randomUUID() }) }).then(handle);
  }
  async function mdDo(body, message) {
    try {
      await mdWrite(body);
      toast(message || 'Saved. The next sync will update the totals.');
      markSaved();
    } catch (error) {
      toast(error.message || 'That change could not be saved.');
    }
  }

  const money = cents => (cents < 0 ? '-' : '') + '$' + (Math.abs(cents) / 100).toFixed(2);
  const pts = n => `${n} pt${n === 1 ? '' : 's'}`;
  const dollarsToCents = text => {
    const raw = String(text).trim();
    const negative = raw.startsWith('..');
    const n = Math.round(Number((negative ? raw.slice(2) : raw).replace(/[$,]/g, '')) * 100);
    return Number.isFinite(n) && n > 0 ? (negative ? -n : n) : null;
  };
  const isList = m => m.settings && m.settings.dates_enabled === false;
  function recalculateTaskPointTotals(data) {
    for (const module of data.modules || []) {
      if (module.type !== 'tasks') continue;
      const rows = (data.tasks || []).filter(task => Number(task.module_id) === Number(module.id));
      module.day_done = rows.reduce((sum, task) => sum + (task.done
        ? Number(task.points_awarded ?? task.points_possible ?? 0) : 0), 0);
      module.day_possible = rows.reduce((sum, task) => sum + Number(task.points_possible || 0), 0);
    }
    for (const group of data.point_groups || []) {
      const modules = (data.modules || []).filter(module => module.type === 'tasks' && module.points_enabled
        && Number(module.point_group_id) === Number(group.id));
      group.day_done = modules.reduce((sum, module) => sum + Number(module.day_done || 0), 0);
      group.day_possible = modules.reduce((sum, module) => sum + Number(module.day_possible || 0), 0);
    }
  }

  // Apply the longest matching rule from this task's module.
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

  // Reordering, as in the original Tasks list: an iOS-style switch, a ⠿ handle, and a saved order.
  // Works with a mouse and with touch (pointer events).
  // Each module has its own switch. Default on, like the original list.
  const reorderKey = moduleId => `sts-module-reorder-${moduleId}`;
  function reorderOn(moduleId) {
    try { return localStorage.getItem(reorderKey(moduleId)) !== 'off'; } catch { return true; }
  }
  function reorderSwitch(moduleId, onChange) {
    const sw = el('button', { type: 'button', class: 'ios-switch', role: 'switch', 'aria-label': 'Reorder tasks in this list',
      'aria-checked': reorderOn(moduleId) ? 'true' : 'false' }, el('span', { class: 'ios-switch-knob', 'aria-hidden': 'true' }));
    sw.onclick = () => {
      const next = !reorderOn(moduleId);
      try { localStorage.setItem(reorderKey(moduleId), next ? 'on' : 'off'); } catch {}
      onChange(next);
    };
    return el('div', { class: 'task-reorder-setting' }, el('span', { text: 'Reorder' }), sw);
  }
  function dragHandle(label) {
    const handle = el('button', { type: 'button', class: 'task-drag-handle', 'aria-label': `Reorder ${label}`, title: 'Hold and drag to reorder' },
      el('span', { text: '⠿', 'aria-hidden': 'true' }));
    handle.style.touchAction = 'none';
    return handle;
  }
  // Rows with data-task-id can be dragged by their handle. onSave gets the new id order.
  function enableReorder(list, onSave) {
    const rows = () => [...list.querySelectorAll('li[data-task-id]')];
    const ids = () => rows().map(r => Number(r.dataset.taskId));
    list.querySelectorAll('.task-drag-handle').forEach(handle => {
      if (handle.dataset.reorderReady === 'true') return;
      handle.dataset.reorderReady = 'true';
      handle.addEventListener('pointerdown', event => {
        event.preventDefault();
        const row = handle.closest('li[data-task-id]');
        const before = ids().join(',');
        row.classList.add('dragging');
        handle.setPointerCapture(event.pointerId);
        const move = e => {
          const anchor = rows().filter(r => r !== row)
            .find(r => e.clientY < r.getBoundingClientRect().top + r.getBoundingClientRect().height / 2);
          if (anchor) { if (row.nextElementSibling !== anchor) list.insertBefore(row, anchor); }
          else if (list.lastElementChild !== row) list.appendChild(row);
        };
        const end = () => {
          handle.removeEventListener('pointermove', move);
          handle.removeEventListener('pointerup', end);
          handle.removeEventListener('pointercancel', end);
          row.classList.remove('dragging');
          const after = ids().join(',');
          if (after !== before) {
            rows().forEach((item, index) => { item.dataset.taskOrder = String(index); });
            onSave(ids());
          }
        };
        handle.addEventListener('pointermove', move);
        handle.addEventListener('pointerup', end);
        handle.addEventListener('pointercancel', end);
      });
    });
  }
  window.moduleReorder = { reorderOn, reorderSwitch, dragHandle, enable: enableReorder };

  // One row in the app's list style: checkbox, title and meta, then actions.
  function listRow(box, title, meta, actions) {
    return el('li', {}, box,
      el('div', { class: 'body' }, el('div', { class: 'title', text: title }), meta ? el('div', { class: 'meta', text: meta }) : null),
      actions || null);
  }

  // The completion body queued by the checkbox. Shared so the sort and the checkbox agree.
  function completionFor(t) {
    const taskId = typeof resolveTaskId === 'function' ? resolveTaskId(t.task_id) : t.task_id;
    return t.repeats
      ? { action: 'task_occurrence_set', task_id: taskId, occurrence_date: t.occurrence_date, points_awarded: t.points_possible ?? 0 }
      : { action: 'task_set_done', id: taskId };
  }
  // Done state as the user last set it on this device (a queued change), else the server's value.
  const isTaskDone = t => !!pendingTaskDone('/modules-api.php', completionFor(t), t.done);
  const taskSortOrder = t => Number.isFinite(Number(t.sort_order)) ? Number(t.sort_order) : Number.MAX_SAFE_INTEGER;
  const compareTasks = (a, b) => Number(isTaskDone(a)) - Number(isTaskDone(b)) || taskSortOrder(a) - taskSortOrder(b);
  function sortTaskRows(list) {
    if (!list) return;
    const items = [...list.children].filter(row => row.hasAttribute('data-task-order'));
    items.sort((a, b) => Number(a.classList.contains('done')) - Number(b.classList.contains('done'))
      || Number(a.dataset.taskOrder) - Number(b.dataset.taskOrder));
    items.forEach(row => list.append(row));
  }

  function taskRow(t, date, canReorder, onRemove, timeless = false, module = null, rules = [], onToday = null, onCompletion = null) {
    const box = el('input', { type: 'checkbox', 'aria-label': `Done: ${t.title}` });
    const completion = completionFor(t);
    box.checked = isTaskDone(t);
    box.onchange = () => {
      try {
        queueTaskCompletion('/modules-api.php', { ...completion, done: box.checked,
          ...(t.repeats ? {} : { completed_on: box.checked ? date : null }) });
        const row = box.closest('li');
        row?.classList.toggle('done', box.checked);
        t.done = box.checked;
        sortTaskRows(row?.parentElement);
        updateModuleDayCache(timeless ? null : date, cached => {
          const task = (cached.tasks || []).find(item => Number(item.task_id) === Number(t.task_id)
            && (timeless || item.occurrence_date === t.occurrence_date));
          if (!task) return;
          task.done = box.checked;
          task.points_awarded = box.checked ? Number(task.points_possible || 0) : null;
          for (const mod of cached.modules || []) {
            if (Number(mod.id) !== Number(task.module_id) || mod.settings?.dates_enabled === false) continue;
            const moduleTasks = cached.tasks.filter(item => Number(item.module_id) === Number(mod.id));
            mod.day_done = moduleTasks.reduce((sum, item) => sum + (item.done ? Number(item.points_awarded ?? item.points_possible ?? 0) : 0), 0);
          }
        });
        t.points_awarded = box.checked ? Number(t.points_possible || 0) : null;
        onCompletion?.(t, box.checked);
      } catch (error) { box.checked = !box.checked; toast(error.message); }
    };
    const meta = [t.carried ? `from ${t.occurrence_date}` : null, t.points_possible != null ? pts(t.points_possible) : null].filter(Boolean).join(' · ');
    const remove = el('button', { type: 'button', class: 'del', 'aria-label': 'Remove for this day', text: '×',
      onclick: () => {
        try {
          if (t._pendingMutationId) cancelQueuedTaskMutation(t._pendingMutationId, t.task_id);
          else queueTaskMutation('/modules-api.php', t.repeats
            ? { action: 'task_dismiss', task_id: t.task_id, occurrence_date: t.occurrence_date }
            : { action: 'task_remove', id: t.task_id });
          onRemove?.(t);
          const parent = row.parentElement;
          row.remove();
          if (parent && !parent.querySelector('li[data-task-id], li:not(.muted)')) {
            parent.replaceChildren(el('li', { class: 'muted', text: 'Nothing for today.' }));
          }
        } catch (error) { toast(error.message || 'That change could not be queued.'); }
      } });
    // A carried-over repeating occurrence can move independently of its series.
    const today = t.carried
      ? el('button', { type: 'button', class: 'link', text: 'Today', 'aria-label': `Move ${t.title} to today`,
        onclick: () => onToday ? onToday(t, row) : mdDo({ action: 'task_update', id: t.task_id, due_date: date }, 'Moved to today.') })
      : null;
    const editable = !DEMO_MODE && !t._pendingMutationId;
    const body = el('div', { class: `body${editable ? ' task-edit-trigger' : ''}`,
      ...(editable ? { role: 'button', tabindex: '0', 'aria-label': `Edit task ${t.title}` } : {}) },
      el('div', { class: 'title', text: t.title }), meta ? el('div', { class: 'meta', text: meta }) : null);
    const row = el('li', {}, box, body, el('span', { class: 'row-actions' }, today, remove));
    row.dataset.taskOrder = String(taskSortOrder(t));
    row.classList.toggle('done', box.checked);
    if (editable) {
      const beginEdit = () => {
        const title = el('input', { value: t.title, maxlength: 255, autocomplete: 'off', 'aria-label': 'Task title' });
        const editPoints = module?.points_enabled && !timeless
          ? el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, class: 'pts-in',
            placeholder: 'auto', value: t.points_source !== 'rule' && t.points != null ? String(t.points) : '', 'aria-label': 'Points' })
          : null;
        const previewPoints = () => {
          if (!editPoints) return;
          const suggested = editPoints.value === '' ? autoPoints(title.value, rules, module.id) : null;
          editPoints.placeholder = suggested == null ? 'auto' : `auto ${suggested}`;
          editPoints.setAttribute('aria-label', suggested == null ? 'Points' : `Points; automatic ${suggested}`);
        };
        title.addEventListener('input', previewPoints);
        editPoints?.addEventListener('input', previewPoints);
        previewPoints();
        const form = el('form', { class: 'row-form edit', onsubmit: async event => {
          event.preventDefault();
          const nextTitle = title.value.trim();
          if (!nextTitle) return toast('Type the task first.');
          try {
            const body = { action: 'task_update', id: t.task_id, title: await encryptText(nextTitle) };
            if (editPoints) {
              const manual = editPoints.value.trim() !== '';
              const automatic = manual ? null : autoPoints(nextTitle, rules, module.id);
              body.points = manual ? Number(editPoints.value) : automatic;
              body.points_source = manual ? 'manual' : automatic !== null ? 'rule' : null;
            }
            await mdWrite(body);
            t.title = nextTitle;
            if (editPoints) {
              const manual = editPoints.value.trim() !== '';
              const automatic = manual ? null : autoPoints(nextTitle, rules, module.id);
              t.points = manual ? Number(editPoints.value) : automatic;
              t.points_source = manual ? 'manual' : automatic !== null ? 'rule' : null;
              t.points_possible = module.points_enabled
                ? (t.points ?? Number(module.settings?.points_default || 0)) : null;
            }
            updateModuleDayCache(null, cached => {
              for (const item of cached.tasks || []) {
                if (Number(item.task_id) !== Number(t.task_id)) continue;
                item.title = t.title;
                item.points = t.points;
                item.points_source = t.points_source;
                item.points_possible = t.points_possible;
              }
              recalculateTaskPointTotals(cached);
            });
            recalculateTaskPointTotals(day);
            onCompletion?.(t, !!t.done);
            markSaved();
            toast('Task saved.');
            // Replace only this row. A full render used to close every other
            // task editor and discard its unsaved fields.
            row.replaceWith(taskRow(t, date, canReorder, onRemove, timeless, module, rules, onToday, onCompletion));
          } catch (error) { toast(error.message || 'Task could not be saved.'); }
        } }, title, editPoints,
          el('button', { class: 'primary', type: 'submit', text: 'Save' }),
          el('button', { class: 'link', type: 'button', text: 'Cancel',
            onclick: () => row.replaceWith(taskRow(t, date, canReorder, onRemove, timeless, module, rules, onToday, onCompletion)) }));
        row.replaceChildren(form);
        title.focus();
      };
      body.addEventListener('click', beginEdit);
      body.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); beginEdit(); }
      });
    }
    if (canReorder) {
      row.dataset.taskId = String(t.task_id);
      row.prepend(dragHandle(t.title));
    }
    return row;
  }

  function tasksModule(m, day, rules, date) {
    const rows = day.tasks.filter(t => t.module_id === m.id);
    const carriedRows = rows.filter(t => t.carried);
    const todayRows = rows.filter(t => !t.carried);
    const add = el('input', { 'aria-label': 'New task', maxlength: 255, autocomplete: 'off', placeholder: 'Add a task for today', enterkeyhint: 'next' });
    const addPts = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, 'aria-label': 'Points', placeholder: 'pts', class: 'pts-in', enterkeyhint: 'done' });
    const list = isList(m);
    const previewPoints = () => {
      const suggested = !list && m.points_enabled && addPts.value === '' ? autoPoints(add.value, rules, m.id) : null;
      addPts.placeholder = suggested == null ? 'pts' : `auto ${suggested}`;
      addPts.setAttribute('aria-label', suggested == null ? 'Points' : `Points; automatic ${suggested}`);
    };
    add.addEventListener('input', previewPoints);
    addPts.addEventListener('input', previewPoints);
    previewPoints();
    const canReorder = reorderOn(m.id);
    const pointsSummary = m.points_enabled && !list
      ? el('p', { class: 'muted', text: `${pts(m.day_done)} of ${pts(m.day_possible)}` }) : null;
    const updateTaskGroupProgress = () => {
      const moduleTasks = day.tasks.filter(item => Number(item.module_id) === Number(m.id));
      m.day_done = moduleTasks.reduce((sum, item) => sum + (item.done ? Number(item.points_awarded ?? item.points_possible ?? 0) : 0), 0);
      m.day_possible = moduleTasks.reduce((sum, item) => sum + Number(item.points_possible || 0), 0);
      if (pointsSummary) pointsSummary.textContent = `${pts(m.day_done)} of ${pts(m.day_possible)}`;
      refreshGroupProgressChip(day, m.point_group_id);
    };
    const removeLocalTask = task => {
      day.tasks = day.tasks.filter(item => !(item.task_id === task.task_id && (list || item.occurrence_date === task.occurrence_date)));
      updateModuleDayCache(list ? null : date, cached => {
        cached.tasks = (cached.tasks || []).filter(item => !(item.task_id === task.task_id && (list || item.occurrence_date === task.occurrence_date)));
        for (const mod of cached.modules || []) {
          if (Number(mod.id) !== Number(m.id)) continue;
          const remaining = cached.tasks.filter(item => Number(item.module_id) === Number(m.id));
          mod.day_done = remaining.reduce((sum, item) => sum + (item.done ? Number(item.points_awarded ?? item.points_possible ?? 0) : 0), 0);
          mod.day_possible = remaining.reduce((sum, item) => sum + Number(item.points_possible ?? 0), 0);
        }
      });
      updateTaskGroupProgress();
    };
    const orderedRows = todayRows.slice().sort(compareTasks);
    const taskList = el('ul', { class: 'list task-reorder-list' }, orderedRows.length ? orderedRows.map(t => taskRow(t, date, canReorder, removeLocalTask, list, m, rules, null, updateTaskGroupProgress)) : el('li', { class: 'muted', text: 'Nothing for today.' }));
    const saveOrder = ids => queueTaskMutation('/modules-api.php', { action: 'task_reorder', module_id: m.id, ids });
    if (canReorder && rows.length) enableReorder(taskList, saveOrder);
    const moveToday = (task, row) => {
      try {
        // A task can still be represented by its temporary negative browser ID if
        // it was created locally and the server acknowledgement raced with this
        // click. Resolve it the same way as completion actions before queuing the
        // move; the queue can still translate an unresolved temporary ID after
        // the preceding create mutation is acknowledged.
        const taskId = typeof resolveTaskId === 'function' ? resolveTaskId(task.task_id) : task.task_id;
        const oldOccurrence = task.occurrence_date;
        const isRepeating = !!task.repeats;
        const alreadyToday = isRepeating && day.tasks.some(item => Number(item.task_id) === Number(task.task_id)
          && item.occurrence_date === date);
        const firstOrder = [...taskList.children]
          .filter(item => item.hasAttribute('data-task-order'))
          .reduce((min, item) => Math.min(min, Number(item.dataset.taskOrder)), 0);
        const topOrder = firstOrder - 1;
        queueTaskMutation('/modules-api.php', { action: 'task_move_today', id: taskId, due_date: date,
          ...(isRepeating ? { occurrence_date: oldOccurrence } : {}) });
        task.carried = false;
        if (!isRepeating) task.due_date = date;
        task.occurrence_date = date;
        task.sort_order = topOrder;
        updateModuleDayCache(date, cached => {
          const items = cached.tasks || [];
          const targetExists = isRepeating && items.some(entry => Number(entry.task_id) === Number(task.task_id)
            && entry.occurrence_date === date);
          cached.tasks = items.filter(entry => !(Number(entry.task_id) === Number(task.task_id)
            && entry.occurrence_date === oldOccurrence));
          if (!targetExists) cached.tasks.unshift({ ...task, carried: false, occurrence_date: date,
            ...(isRepeating ? {} : { due_date: date }), sort_order: topOrder });
        });
        const carriedListNode = row.parentElement;
        const carriedSection = carriedListNode?.parentElement;
        row.remove();
        if (!alreadyToday) taskList.prepend(taskRow(task, date, canReorder, removeLocalTask, list, m, rules, null, updateTaskGroupProgress));
        else day.tasks = day.tasks.filter(item => item !== task);
        if (carriedListNode && !carriedListNode.querySelector('li')) carriedSection?.remove();
        sortTaskRows(taskList);
        if (canReorder) enableReorder(taskList, saveOrder);
      } catch (error) { toast(error.message || 'Task could not be moved to today.'); }
    };
    const carriedList = carriedRows.length ? el('section', { class: 'carried-over-section' },
      el('h3', { text: 'Carried over' }),
      el('ul', { class: 'list' }, carriedRows.slice().sort(compareTasks)
        .map(t => taskRow(t, date, false, removeLocalTask, list, m, rules, moveToday, updateTaskGroupProgress)))) : null;
    const addTask = async () => {
      const text = add.value.trim();
      if (!text) { add.focus({ preventScroll: true }); return toast('Type the task first.'); }
      const manual = list || addPts.value === '' ? null : Number(addPts.value);
      const auto = manual === null && m.points_enabled ? autoPoints(text, rules, m.id) : null;
      const points = manual !== null ? manual : auto;
      try {
        const localTaskId = -Date.now();
        const firstOrder = [...taskList.children]
          .filter(item => item.hasAttribute('data-task-order'))
          .reduce((min, item) => Math.min(min, Number(item.dataset.taskOrder)), 0);
        const topOrder = firstOrder - 1;
        const mutationId = queueTaskMutation('/modules-api.php', { action: 'task_create', module_id: m.id, title: await encryptText(text),
          due_date: list ? null : date,
          points, points_source: manual !== null ? 'manual' : auto !== null ? 'rule' : null, local_task_id: localTaskId });
        const pending = { task_id: localTaskId, module_id: Number(m.id), title: text, notes: null,
          repeats: false, due_date: list ? null : date, occurrence_date: date,
          points_possible: points == null ? null : Number(points), points_awarded: null,
          done: false, carried: false, sort_order: topOrder, _pendingMutationId: mutationId };
        day.tasks.unshift(pending);
        updateTaskGroupProgress();
        updateModuleDayCache(list ? null : date, cached => {
          const occurrence = list ? cached.date : date;
          cached.tasks = [{ ...pending, occurrence_date: occurrence }, ...(cached.tasks || [])];
        });
        taskList.querySelector('.muted')?.remove();
        taskList.prepend(taskRow(pending, date, canReorder, removeLocalTask, list, m, rules, null, updateTaskGroupProgress));
        if (canReorder) enableReorder(taskList, saveOrder);
        sortTaskRows(taskList);
        add.value = ''; addPts.value = '';
        previewPoints();
        add.focus({ preventScroll: true });
      } catch (error) { toast(error.message || 'That task could not be queued.'); }
    };
    const addButton = el('button', { type: 'button', class: 'primary', text: 'Add', onclick: addTask });
    add.addEventListener('keydown', event => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      addButton.focus({ preventScroll: true });
    });
    if (!list) addPts.addEventListener('keydown', event => {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      addTask();
    });
    return el('section', { class: 'module-detail-card md-module module-kind-tasks' },
      el('div', { class: 'task-section-heading' }, el('h2', { text: m.name }), reorderSwitch(m.id, () => render())),
      pointsSummary,
      el('div', { class: 'row-form' }, add, list ? null : addPts, addButton),
      taskList,
      carriedList);
  }

  function goalsModule(m, day, date) {
    const rows = day.goals.filter(g => g.module_id === m.id)
      .sort((a, b) => Number(!!a.checked_today) - Number(!!b.checked_today));
    const list = el('ul', { class: 'list' });
    const items = rows.length ? rows.map(g => {
      const box = el('input', { type: 'checkbox', 'aria-label': `Done today: ${g.title}`, checked: !!g.checked_today });
      const meta = el('div', { class: 'meta', text: `${g.week_count} of ${g.target_per_week} this week${g.category ? ` · ${g.category}` : ''}` });
      const badges = el('span', { class: 'goal-weekday-badges', 'aria-label': 'Days completed this week' });
      const updateBadges = () => {
        badges.replaceChildren();
        const checkedDays = [...new Set(g.checked_days || [])].sort();
        // Day markers make repeated weekly goals scannable without replacing
        // the checkbox that records today's completion.
        if (Number(g.target_per_week) > 1) for (const checkedDate of checkedDays) {
          const dayName = fmtWeekday(checkedDate);
          badges.append(el('span', { class: 'goal-weekday-badge', title: dayName, 'aria-label': dayName, text: dayName.slice(0, 1) }));
        }
      };
      updateBadges();
      const body = el('div', { class: 'body' }, el('div', { class: 'title', text: g.title }), meta);
      const row = el('li', { class: 'goal-check-row' }, box, body, badges);
      row.classList.toggle('done', box.checked);
      box.onchange = () => {
        const checked = box.checked;
        try {
          queueTaskMutation('/modules-api.php', { action: 'goal_check_set', goal_id: g.id, check_date: date, checked },
            `/modules-api.php|goal_check_set|${g.id}|${date}`);
          const days = new Set(g.checked_days || []);
          if (checked) days.add(date); else days.delete(date);
          g.checked_days = [...days].sort();
          g.week_count = g.checked_days.length;
          g.checked_today = checked;
          meta.textContent = `${g.week_count} of ${g.target_per_week} this week${g.category ? ` · ${g.category}` : ''}`;
          updateBadges();
          row.classList.toggle('done', checked);
          moveCompletedToBottom(list);
          updateModuleDayCache(null, cached => {
            if (cached.week_start !== day.week_start || !Array.isArray(cached.goals)) return;
            const item = cached.goals.find(x => Number(x.id) === Number(g.id));
            if (!item) return;
            const cachedDays = new Set(item.checked_days || []);
            if (checked) cachedDays.add(date); else cachedDays.delete(date);
            item.checked_days = [...cachedDays].sort();
            item.week_count = item.checked_days.length;
            item.checked_today = item.checked_days.includes(cached.date);
          });
          render();
        } catch (error) { box.checked = !checked; toast(error.message || 'Goal check could not be saved.'); }
      };
      return row;
    }) : [el('li', { class: 'muted', text: 'No goals this week. Plan them on the Plan tab.' })];
    list.append(...items);
    const completedThisWeek = rows.reduce((sum, goal) => sum + Number(goal.week_count || 0), 0);
    return el('section', { class: 'module-detail-card md-module module-kind-goals' },
      el('div', { class: 'md-head' }, el('h2', { text: m.name }),
        el('span', { class: 'meta', text: `${completedThisWeek} this week` })), list);
  }

  function budgetCard(b, date) {
    const amountLine = () => b.amount_cents == null
      ? `${money(b.spent_cents)} spent · no amount set for this period`
      : `${money(b.spent_cents)} of ${money(b.amount_cents)} · ${money(b.remaining_cents)} left`;
    const amountSummary = el('span', { class: 'muted', text: amountLine() });
    const amount = el('input', { type: 'text', inputmode: 'decimal', class: 'amt-in', placeholder: '0.00', autocomplete: 'off', 'aria-label': 'Amount in dollars' });
    const reason = el('input', { placeholder: 'What for?', maxlength: 255, autocomplete: 'off', 'aria-label': 'What for' });
    reason.style.flex = '1';
    let chosen = null;
    const chips = b.categories.map(c => {
      const chip = el('button', { type: 'button', class: 'chip', text: c.name });
      chip.onclick = () => {
        chosen = chosen === c.id ? null : c.id;
        chips.forEach((x, i) => x.className = 'chip' + (chosen !== null && b.categories[i].id === chosen ? ' sel' : ''));
      };
      return chip;
    });
    const expenseRows = el('ul', { class: 'list' });
    const updateBudgetCaches = (expense, direction) => {
      const ids = new Set([expense.id, expense.local_id].filter(value => value != null).map(Number));
      if (expense.expense_date >= b.period_start && expense.expense_date <= b.period_end) {
        b.spent_cents = Number(b.spent_cents || 0) + direction * Number(expense.amount_cents);
        if (b.remaining_cents != null) b.remaining_cents -= direction * Number(expense.amount_cents);
        const localCategory = (b.categories || []).find(category => Number(category.id) === Number(expense.category_id));
        if (localCategory) localCategory.spent_cents = Number(localCategory.spent_cents || 0) + direction * Number(expense.amount_cents);
      }
      if (expense.expense_date === date) {
        const existing = b.expenses_today || [];
        b.expenses_today = direction > 0
          ? (existing.some(item => Number(item.id) === Number(expense.id)) ? existing : [...existing, expense])
          : existing.filter(item => !ids.has(Number(item.id)));
      }
      updateModuleDayCache(null, cached => {
        for (const budget of cached.budgets || []) {
          if (Number(budget.id) !== Number(b.id)) continue;
          if (expense.expense_date >= budget.period_start && expense.expense_date <= budget.period_end) {
            budget.spent_cents = Number(budget.spent_cents || 0) + direction * Number(expense.amount_cents);
            if (budget.remaining_cents != null) budget.remaining_cents -= direction * Number(expense.amount_cents);
            const category = (budget.categories || []).find(c => Number(c.id) === Number(expense.category_id));
            if (category) category.spent_cents = Number(category.spent_cents || 0) + direction * Number(expense.amount_cents);
          }
          if (cached.date === expense.expense_date) {
            const existing = budget.expenses_today || [];
            budget.expenses_today = direction > 0
              ? (existing.some(item => Number(item.id) === Number(expense.id)) ? existing : [...existing, expense])
              : existing.filter(item => !ids.has(Number(item.id)));
          }
        }
      });
      amountSummary.textContent = amountLine();
    };
    const editExpense = (row, expense) => {
      const dayInput = el('input', { type: 'date', value: expense.expense_date, 'aria-label': 'Expense date' });
      const amountInput = el('input', { type: 'text', inputmode: 'decimal', class: 'amt-in',
        value: expense.amount_cents < 0 ? `..${(Math.abs(expense.amount_cents) / 100).toFixed(2)}` : (expense.amount_cents / 100).toFixed(2),
        'aria-label': 'Expense amount' });
      const descriptionInput = el('input', { value: expense.description || '', maxlength: 255,
        placeholder: 'What for?', 'aria-label': 'Expense description' });
      const categoryInput = el('select', { 'aria-label': 'Expense category' },
        el('option', { value: '', text: 'No category' }),
        ...b.categories.map(category => el('option', { value: String(category.id), text: category.name })));
      categoryInput.value = expense.category_id == null ? '' : String(expense.category_id);
      const form = el('form', { class: 'row-form edit budget-expense-edit', onsubmit: async event => {
        event.preventDefault();
        const cents = dollarsToCents(amountInput.value);
        if (cents === null) return toast('Enter a valid amount.');
        if (!dayInput.value) return toast('Choose an expense date.');
        const categoryId = categoryInput.value ? Number(categoryInput.value) : null;
        const next = { ...expense, expense_date: dayInput.value, amount_cents: cents, category_id: categoryId,
          category: b.categories.find(category => Number(category.id) === categoryId)?.name || null,
          description: descriptionInput.value.trim() };
        try {
          await mdWrite({ action: 'expense_update', id: resolveTaskId(expense.id), expense_date: next.expense_date,
            amount_cents: next.amount_cents, category_id: next.category_id,
            description: next.description ? await encryptText(next.description) : null });
          updateBudgetCaches(expense, -1);
          updateBudgetCaches(next, 1);
          Object.assign(expense, next);
          amountSummary.textContent = amountLine();
          markSaved();
          toast('Expense saved.');
          if (next.expense_date === date) row.replaceWith(showExpense(expense));
          else {
            row.remove();
            if (!expenseRows.querySelector('li')) expenseRows.append(el('li', { class: 'muted', text: 'No expenses today.' }));
          }
        } catch (error) {
          row.replaceWith(showExpense(expense));
          toast(error.message || 'Expense could not be saved.');
        }
      } }, dayInput, amountInput, descriptionInput, categoryInput,
      el('button', { class: 'primary', type: 'submit', text: 'Save' }),
      el('button', { class: 'link', type: 'button', text: 'Cancel', onclick: () => row.replaceWith(showExpense(expense)) }));
      row.replaceChildren(form);
      dayInput.focus();
    };
    const showExpense = expense => {
      let row;
      row = listRow(null, expense.description || expense.category || 'Expense',
        `${expense.category ? `${expense.category} · ` : ''}${money(expense.amount_cents)}`,
        el('span', { class: 'row-actions' },
          el('button', { class: 'link', type: 'button', text: 'Edit', 'aria-label': 'Edit expense', onclick: () => editExpense(row, expense) }),
          el('button', { class: 'del', type: 'button', text: '×', 'aria-label': 'Delete expense',
        onclick: async () => {
          let target = null;
          let removed = false;
          try {
            const cancelledCreate = expense._pendingMutationId
              ? cancelQueuedTaskMutation(expense._pendingMutationId, expense.id) : false;
            target = { ...expense, id: resolveTaskId(expense.id) };
            target.local_id = expense.id;
            updateBudgetCaches(target, -1);
            removed = true;
            row.remove();
            if (!expenseRows.querySelector('li:not(.muted)')) expenseRows.append(el('li', { class: 'muted', text: 'No expenses today.' }));
            render();
            if (cancelledCreate) return;
            if (expense._pendingMutationId) {
              try {
                await waitForExpenseCreate(expense._pendingMutationId);
              } catch (error) {
                // If the create failed, remove its still-pending queue entry too.
                if (cancelQueuedTaskMutation(expense._pendingMutationId, expense.id)) return;
                throw error;
              }
              target.id = resolveTaskId(expense.id);
            }
            if (!navigator.onLine) {
              queueTaskMutation('/modules-api.php', { action: 'expense_delete', id: target.id });
              return;
            }
            await mdWrite({ action: 'expense_delete', id: target.id });
            markSaved();
          } catch (error) {
            if (removed && target) {
              updateBudgetCaches(target, 1);
              render();
            }
            toast(error.message || 'Expense could not be removed.');
          }
        } })));
      return row;
    };
    const expenses = b.expenses_today || [];
    expenseRows.append(...(expenses.length ? expenses.map(showExpense) : [el('li', { class: 'muted', text: 'No expenses today.' })]));
    return el('section', { class: 'module-detail-card budget-day module-kind-budget' },
      el('div', { class: 'md-head' }, el('h2', { text: b.name }), amountSummary),
      el('div', { class: 'row-form budget-entry' }, amount, reason,
        el('button', { type: 'button', class: 'primary', text: 'Add', onclick: async () => {
          const cents = dollarsToCents(amount.value);
          if (cents === null) return toast('Enter an amount like 12.50, or ..6.10 for a refund.');
          const text = reason.value.trim();
          try {
            const localId = -Date.now();
            const expense = { id: localId, expense_date: date, amount_cents: cents, category_id: chosen,
              category: b.categories.find(category => Number(category.id) === Number(chosen))?.name || null,
              description: text, _pendingMutationId: null };
            expense._pendingMutationId = queueTaskMutation('/modules-api.php', { action: 'expense_create',
              budget_id: b.id, expense_date: date, amount_cents: cents, category_id: chosen,
              description: text ? await encryptText(text) : null, local_expense_id: localId });
            updateBudgetCaches(expense, 1);
            amount.value = ''; reason.value = ''; chosen = null;
            render();
          } catch (error) { toast(error.message || 'Expense could not be queued.'); }
        } })),
      el('div', { class: 'chips' }, chips),
      el('h3', { text: 'Today' }),
      expenseRows);
  }

  function checkinModule(m, items, date) {
    const rows = items.filter(i => i.module_id === m.id);
    return el('section', { class: 'module-detail-card md-module module-kind-checkin' },
      el('div', { class: 'md-head' }, el('h2', { text: m.name }),
        m.points_enabled ? el('span', { class: 'muted', text: `${pts(m.day_done)} of ${pts(m.day_possible)}` }) : null),
      el('ul', { class: 'list' }, rows.length ? rows.map(i => {
        const box = el('input', { type: 'checkbox', 'aria-label': `Checked: ${i.label}` });
        box.checked = !!i.done;
        box.onchange = () => mdDo(box.checked
          ? { action: 'checkin_entry_set', checkin_id: i.id, entry_date: date, points: i.points_possible ?? 0 }
          : { action: 'checkin_entry_clear', checkin_id: i.id, entry_date: date });
        return listRow(box, i.label, i.points_possible != null ? pts(i.points_possible) : null, null);
      }) : el('li', { class: 'muted', text: 'No check-ins yet. Add them in Settings → Task Modules.' })));
  }

  function groupProgressForDay(day, groupId) {
    if (groupId == null) return null;
    const group = (day.point_groups || []).find(item => Number(item.id) === Number(groupId));
    const members = day.modules.filter(module => module.type === 'tasks' && module.points_enabled
      && module.settings?.dates_enabled !== false && module.settings?.show_day_progress === true
      && Number(module.point_group_id) === Number(groupId));
    if (!group || !members.length) return null;
    const inclusiveDaysLeft = Math.max(1,
      Math.floor((Date.parse(`${day.week_end}T00:00:00Z`) - Date.parse(`${day.date}T00:00:00Z`)) / 86400000) + 1);
    const done = members.reduce((sum, module) => sum + Number(module.day_done || 0), 0);
    const possibleToday = members.reduce((sum, module) => sum + Number(module.day_possible || 0), 0);
    const allHaveWeeklyGoals = members.every(module => module.week_goal != null);
    const target = allHaveWeeklyGoals ? Math.max(done, Math.round(Math.max(0,
      members.reduce((sum, module) => sum + Number(module.week_goal || 0) - Number(module.week_before || 0), 0))
      / inclusiveDaysLeft)) : possibleToday || null;
    return { group, done, target, dayLabel: day.date === today() ? 'today' : fmtDay(day.date),
      progress: target == null ? `${done} pts` : `${done} / ${target} pts` };
  }

  function refreshGroupProgressChip(day, groupId) {
    const progress = groupProgressForDay(day, groupId);
    if (!progress) return;
    const chip = document.querySelector(`.group-progress-chip[data-point-group-id="${Number(groupId)}"]`);
    if (!chip) return;
    chip.setAttribute('aria-label', `${progress.group.name}: ${progress.progress} on ${progress.dayLabel}`);
    const value = chip.querySelector('.group-progress-value');
    const period = chip.querySelector('.group-progress-period');
    if (value) value.textContent = progress.progress;
    if (period) period.textContent = progress.dayLabel;
  }

  // Compact daily pace chips. Task points appear by point group, and only for
  // modules whose settings opt into the Day summary.
  function dayPaceSummary(day) {
    const chips = [];
    const groupedTaskModules = day.modules.filter(m => m.type === 'tasks' && m.points_enabled
      && m.settings?.dates_enabled !== false && m.settings?.show_day_progress === true && m.point_group_id != null);
    const groupIds = [...new Set(groupedTaskModules.map(module => Number(module.point_group_id)))];
    for (const groupId of groupIds) {
      const progress = groupProgressForDay(day, groupId);
      if (!progress) continue;
      chips.push(el('span', { class: 'summary-chip points-summary-chip group-progress-chip',
        'data-point-group-id': String(groupId),
        'aria-label': `${progress.group.name}: ${progress.progress} on ${progress.dayLabel}` },
        el('span', { class: 'group-progress-name', text: progress.group.name }),
        el('strong', { class: 'group-progress-value', text: progress.progress }),
        el('span', { class: 'group-progress-period', text: progress.dayLabel })));
    }
    for (const b of day.budgets) {
      const inclusiveDaysLeft = end => Math.max(1, Math.floor((Date.parse(`${end}T00:00:00Z`) - Date.parse(`${day.date}T00:00:00Z`)) / 86400000) + 1);
      const dayLabel = day.date === today() ? 'today' : fmtDay(day.date);
      const todaySpent = (b.expenses_today || []).reduce((sum, expense) => sum + Number(expense.amount_cents || 0), 0);
      const target = b.amount_cents == null ? null : Math.max(todaySpent,
        Math.round(Math.max(0, Number(b.amount_cents) - (Number(b.spent_cents || 0) - todaySpent)) / inclusiveDaysLeft(b.period_end)));
      const label = day.budgets.length > 1 ? `${b.name} · ` : '';
      chips.push(el('span', { class: 'summary-chip budget-summary-chip', text: target == null
        ? `${label}${money(todaySpent)} spent ${dayLabel} · no budget set` : `${label}${money(todaySpent)} / ${money(target)} ${dayLabel}` }));
    }
    if (!chips.length) return null;
    const notes = [];
    if (groupedTaskModules.some(m => m.week_goal != null)) notes.push('Suggested group pace from your weekly plan; not a daily goal.');
    if (day.budgets.some(b => b.amount_cents != null)) notes.push('Suggested spending pace accounts for expenses already recorded later this period.');
    return el('div', { class: 'day-summary' }, ...chips,
      notes.length ? el('span', { class: 'pace-note', text: notes.join(' ') }) : null);
  }

  // A module's summary, for its card.
  function summaryFor(m, day) {
    if (m.type === 'tasks') {
      const rows = day.tasks.filter(t => t.module_id === m.id);
      return `${rows.filter(t => t.done).length} of ${rows.length} done${m.points_enabled && m.settings?.dates_enabled !== false ? ` · ${pts(m.day_done)} of ${pts(m.day_possible)}` : ''}`;
    }
    if (m.type === 'goals') {
      const g = day.goals.filter(x => x.module_id === m.id);
      return `${g.filter(x => x.checked_today).length} of ${g.length} checked today`;
    }
    if (m.type === 'checkin') {
      const c = day.checkins.filter(x => x.module_id === m.id);
      return `${c.filter(x => x.done).length} of ${c.length} checked${m.points_enabled ? ` · ${pts(m.day_done)}` : ''}`;
    }
    if (m.type === 'budget') {
      return day.budgets.filter(b => b.module_id === m.id).map(b => `${b.name}: ${money(b.spent_cents)} spent`).join(' · ');
    }
    return '';
  }

  // Entry point: called by renderDay when the module Day view is turned on.
  window.renderModuleDayScreen = async function (date, epoch) {
    let day, settings, legacy = null;
    try {
      const legacyRead = accountSettings?.lms?.enabled ? get({ view: 'day', date }).catch(() => null) : Promise.resolve(null);
      [day, settings, legacy] = await Promise.all([moduleFetch('day', { date }), moduleFetch('settings'), legacyRead]);
    } catch (error) {
      if (!renderIsCurrent(epoch, 'day')) return;
      replaceContent(viewHeading('Day', date, () => shift(-1), () => shift(1), goToday),
        el('p', { class: 'muted', text: 'The Day view could not be loaded. Check your connection and try again.' }));
      return;
    }
    if (!renderIsCurrent(epoch, 'day') || S.date !== date) return;
    applyModuleDisplaySettings(settings);
    const rules = settings.task_rules || [];
    // LMS assignments come from the existing day view.
    if (!renderIsCurrent(epoch, 'day') || S.date !== date) return;
    const layoutFor = (key, moduleSettings = null) => (moduleLayout('day', key, moduleSettings) === 'list' ? 'list' : 'card');
    const lms = legacy && legacy.lms_enabled ? {
      layout: layoutFor('assignments'),
      summary: plural(legacy.lms_assignments.length, 'assignment'),
      rows: legacy.lms_assignments,
    } : null;
    const nodesFor = m => {
      if (m.type === 'tasks') return [tasksModule(m, day, rules, date)];
      if (m.type === 'goals') return [goalsModule(m, day, date)];
      if (m.type === 'checkin') return [checkinModule(m, day.checkins, date)];
      if (m.type === 'budget') return day.budgets.filter(b => b.module_id === m.id).map(b => budgetCard(b, date));
      return [];
    };
    // A card opened full-screen (S.dayModule is set by the card).
    const moduleDateNav = date === today()
      ? () => daySwitch(() => shift(-1), () => shift(1))
      : () => dateNav(fmtDay(date), () => shift(-1), () => shift(1), goToday);
    if (S.dayModule === 'assignments' && lms) {
      showModuleScreen('day', 'assignments', 'LMS assignments', date,
        el('div', { class: 'module-stack day-module-stack' }, lmsAssignmentsSection(lms.rows, date, date)), moduleDateNav);
      return;
    }
    const customModules = day.custom_modules || [];
    const customOpen = S.dayModule?.startsWith('cm-')
      ? customModules.find(m => `cm-${m.id}` === S.dayModule) : null;
    if (customOpen) {
      const nav = date === today()
        ? () => daySwitch(() => shift(-1), () => shift(1))
        : () => dateNav(fmtDay(date), () => shift(-1), () => shift(1), goToday);
      showModuleScreen('day', S.dayModule, customOpen.name, date,
        customModuleSection(customOpen, true), nav);
      return;
    }
    const open = S.dayModule ? day.modules.find(m => `mod-${m.id}` === S.dayModule) : null;
    if (open) {
      showModuleScreen('day', `mod-${open.id}`, open.name, date,
        el('div', { class: 'module-stack day-module-stack' }, nodesFor(open)), moduleDateNav);
      return;
    }
    S.dayModule = null;
    const blocks = day.modules.map(m => {
      const key = `mod-${m.id}`;
      const tasks = day.tasks.filter(t => Number(t.module_id) === Number(m.id));
      const goals = day.goals.filter(g => Number(g.module_id) === Number(m.id));
      const checkins = day.checkins.filter(c => Number(c.module_id) === Number(m.id));
      const budgets = day.budgets.filter(b => Number(b.module_id) === Number(m.id));
      const done = m.type === 'tasks' ? tasks.filter(t => t.done).length
        : m.type === 'goals' ? goals.filter(g => g.checked_today).length
          : m.type === 'checkin' ? checkins.filter(c => c.done).length : 0;
      const count = m.type === 'tasks' ? tasks.length : m.type === 'goals' ? goals.length
        : m.type === 'checkin' ? checkins.length : budgets.length;
      const summary = m.type === 'budget'
        ? budgets.map(b => `${money(b.spent_cents)} spent`).join(' · ') || 'No spending recorded'
        : m.points_enabled ? `${pts(m.day_done)} of ${pts(m.day_possible)} · ${done} of ${count} complete`
          : `${done} of ${count} complete`;
      return { key, name: m.name, kind: m.type, layout: layoutFor(key, m.settings), summary,
        description: 'Open to view and update', nodes: nodesFor(m) };
    });
    for (const m of customModules) {
      const key = `cm-${m.id}`;
      const total = m.items.length;
      const done = m.items.filter(i => i.checked).length;
      blocks.push({ key, name: m.name, kind: 'custom', layout: layoutFor(key),
        summary: `${done} of ${total} complete`, description: 'Open to view and update',
        nodes: [customModuleSection(m, true)] });
    }
    if (lms) blocks.push({ key: 'assignments', name: 'LMS assignments', kind: 'assignments', layout: lms.layout,
      summary: plural(lms.rows.length, 'assignment'), description: 'Open to view and update',
      nodes: [lmsAssignmentsSection(lms.rows, date, date)] });
    const ordered = orderedModuleKeys(S.dayModuleOrder, blocks.map(b => b.key))
      .map(key => blocks.find(b => b.key === key)).filter(Boolean);
    const renderBlock = b => b.layout === 'card'
      ? moduleCard('day', b.key, b.name, b.summary, b.description, b.kind)
      : el('section', { class: `preview-module preview-layout-list module-kind-${b.kind}`,
        'data-module-key': `day-${b.key}` }, b.nodes);
    replaceContent(
      dayViewHeading(date, () => shift(-1), () => shift(1)),
      dayPaceSummary(day),
      el('div', { class: 'day-module-cards' }, ordered.length
        ? ordered.map(renderBlock) : el('p', { class: 'muted', text: 'No modules yet. Add some in Settings → Task Modules.' })));
  };
})();
