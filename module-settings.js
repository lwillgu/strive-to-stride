// Modules panel in Settings. Reads with moduleFetch('settings') and writes with modules-api.php.
// Titles and labels are encrypted in the browser (encryptText) before they are sent.
// Loaded after app.js; app.js calls buildModuleSettingsPanel() while it renders Settings.
(function () {
  const TYPE_LABELS = { tasks: 'Tasks', goals: 'Goals', budget: 'Budget', checkin: 'Check-ins' };

  async function msWrite(body) {
    const result = await fetch('/modules-api.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...body, _mutation_id: crypto.randomUUID() }) }).then(handle);
    try { await applyModuleMutation(body, result); }
    catch (error) {
      moduleViewCache.delete('view=settings');
      console.warn('Settings will refresh on the next visit:', error);
    }
    return result;
  }

  // Runs one write, shows a message, and redraws the Settings screen.
  async function msDo(body, message = 'Saved.') {
    try {
      const result = await msWrite(body);
      toast(message);
      markSaved();
      await render();
      return result;
    } catch (error) {
      toast(error.message || 'That change could not be saved.');
      return null;
    }
  }

  async function msDeleteModule(m, control) {
    if (!confirm(`Permanently delete “${m.name}” and ALL its data, including past history? This cannot be undone.`)) return;
    if (control) control.disabled = true;
    try {
      const result = await msWrite({ action: 'module_delete', id: m.id });
      try {
      const deleted = new Set(result.deleted_task_ids || []);
      const queue = readTaskQueue();
      for (const [key, entry] of Object.entries(queue)) {
        if (entry.endpoint === '/modules-api.php' && deleted.has(Number(entry.body.task_id ?? entry.body.id))) delete queue[key];
      }
      localStorage.setItem(taskQueueKey(), JSON.stringify(queue));
      } catch { /* The server deletion succeeded even if browser storage is unavailable. */ }
      markSaved();
      // Remove the deleted module from cached screens without another read.
      for (const [key, text] of moduleViewCache) {
        const data = JSON.parse(text);
        if (Array.isArray(data.modules)) data.modules = data.modules.filter(item => Number(item.id) !== Number(m.id));
        if (Array.isArray(data.budgets)) data.budgets = data.budgets.filter(item => Number(item.module_id) !== Number(m.id));
        moduleViewCache.set(key, JSON.stringify(data));
        storeOfflineView(`modules:${key}`, data).catch(() => {});
      }
      toast('Module and its data permanently deleted.');
      await render();
    } catch (error) { toast(error.message || 'The module could not be deleted.'); }
    finally { if (control) control.disabled = false; }
  }
  const msDeleteButton = m => {
    const button = el('button', { type: 'button', class: 'danger', text: 'Delete module',
      'aria-label': `Permanently delete ${m.name}` });
    button.onclick = () => msDeleteModule(m, button);
    return button;
  };

  async function msDeleteBudget(b, control) {
    if (!confirm(`Permanently delete “${b.name}” and all its expenses, categories, and budget history? This cannot be undone.`)) return;
    const card = control?.closest('.budget-settings');
    const parent = card?.parentElement;
    const next = card?.nextSibling;
    card?.remove();
    if (control) control.disabled = true;
    try {
      await msWrite({ action: 'budget_delete', id: b.id });
      markSaved();
      toast('Budget and its data permanently deleted.');
      await render();
    } catch (error) {
      if (card && parent) parent.insertBefore(card, next && next.parentElement === parent ? next : null);
      toast(error.message || 'The budget could not be deleted.');
    } finally { if (control) control.disabled = false; }
  }

  // Button and input helpers.
  const msButton = (text, onclick, cls = '') => el('button', { type: 'button', text, class: cls, onclick });
  const msText = (value, label, max = 255) => {
    const input = el('input', { 'aria-label': label, maxlength: max, autocomplete: 'off' });
    input.value = value ?? '';
    return input;
  };
  const msNumber = (value, label) => {
    const input = el('input', { type: 'number', inputmode: 'numeric', min: 0, max: 100, 'aria-label': label });
    input.value = value ?? '';
    return input;
  };
  const msSelect = (options, value, label) => {
    const select = el('select', { 'aria-label': label }, options.map(o => el('option', { value: o.value, text: o.text })));
    select.value = value ?? '';
    return select;
  };
  const msCents = text => {
    const n = Math.round(Number(String(text).replace(/[$,]/g, '')) * 100);
    return Number.isFinite(n) && n >= 0 ? n : null;
  };
  const msNullableInt = text => (String(text).trim() === '' ? null : Number(text));

  // Renames a module, sets its points, and moves it to a point group.
  function msModuleRow(m, groups) {
    const name = msText(m.name, 'Module name', 80);
    const group = msSelect([{ value: '', text: 'No point group' }, ...groups.map(g => ({ value: String(g.id), text: g.name }))],
      m.point_group_id == null ? '' : String(m.point_group_id), 'Point group');
    const pointsOn = el('input', { type: 'checkbox', 'aria-label': 'Count points' });
    pointsOn.checked = !!m.settings.points_enabled;
    const showDayProgress = el('input', { type: 'checkbox', 'aria-label': 'Show grouped points in the Day summary' });
    showDayProgress.checked = m.settings.show_day_progress === true;
    const pointsDefault = msNumber(m.settings.points_default ?? 0, 'Default points');
    const settingsFor = () => ({ ...m.settings, points_enabled: pointsOn.checked, points_default: Number(pointsDefault.value || 0),
      ...(m.type === 'tasks' ? { show_day_progress: showDayProgress.checked } : {}) });

    const rows = [
      el('div', { class: 'row-form' }, name,
        msButton('Save name', () => msDo({ action: 'module_update', id: m.id, name: name.value.trim() }, 'Module renamed.'), 'primary'),
        msButton(m.active ? 'Hide' : 'Show', () => msDo({ action: 'module_update', id: m.id, active: !m.active }, m.active ? 'Module hidden.' : 'Module shown.'))),
      el('p', { class: 'muted', text: `${TYPE_LABELS[m.type] || m.type}${m.active ? '' : ' · hidden'}` }),
    ];
    if (m.type === 'tasks' || m.type === 'checkin') {
      rows.push(el('label', { class: 'check-row' }, pointsOn, ' Count points'),
        m.type === 'tasks' ? el('label', { class: 'check-row' }, showDayProgress, ' Show grouped progress in the Day summary') : null,
        m.type === 'tasks' ? el('label', {}, 'Default points ', pointsDefault) : null,
        m.type === 'tasks' ? el('p', { class: 'muted', text: 'Assign this module to a point group to show its combined daily progress.' }) : null,
        el('div', { class: 'row-form' }, msButton('Save points and display', () => msDo({ action: 'module_update', id: m.id, settings: settingsFor() }, 'Task module settings saved.'))));
    }
    const moduleLayoutKey = `mod-${m.id}`;
    const dayLayout = msSelect([{ value: 'modules', text: 'Card · tap to open' }, { value: 'list', text: 'List · show inline' }],
      moduleLayout('day', moduleLayoutKey, m.settings), 'Day layout');
    const planLayout = msSelect([{ value: 'modules', text: 'Card · tap to open' }, { value: 'list', text: 'List · show inline' }],
      moduleLayout('plan', moduleLayoutKey, m.settings), 'Plan layout');
    const saveViewChoice = (scope, value) => {
      const next = { ...(scope === 'day' ? S.dayModuleLayouts : S.planModuleLayouts),
        [moduleLayoutKey]: value === 'list' ? 'list' : 'modules' };
      saveModuleLayoutsPreference(scope, next);
    };
    dayLayout.addEventListener('change', () => saveViewChoice('day', dayLayout.value));
    planLayout.addEventListener('change', () => saveViewChoice('plan', planLayout.value));
    rows.push(el('div', { class: 'row-form' }, el('label', {}, 'Day ', dayLayout), el('label', {}, 'Plan ', planLayout)));
    rows.push(el('label', {}, 'Point group ', group),
      msButton('Set group', () => msDo({ action: 'module_update', id: m.id, point_group_id: group.value === '' ? null : Number(group.value) }, 'Point group saved.')));
    return el('div', { class: 'card module-settings-row' }, rows);
  }

  function msAddModule(groupsDone) {
    const type = msSelect(Object.entries(TYPE_LABELS).map(([value, text]) => ({ value, text })), 'tasks', 'Module type');
    const name = msText('', 'New module name', 80);
    return el('div', { class: 'card' },
      el('h3', { text: 'Add a module' }),
      el('p', { class: 'muted', text: 'Tasks, goals, budgets, and check-ins can each have as many modules as you need.' }),
      el('div', { class: 'row-form' }, type, name,
        msButton('Add module', async () => {
          if (!name.value.trim()) return toast('Give the module a name.');
          const created = await msWrite({ action: 'module_create', type: type.value, name: name.value.trim() }).catch(e => { toast(e.message); return null; });
          if (!created) return;
          // A budget module needs its first budget, starting with the default categories.
          if (type.value === 'budget') await msWrite({ action: 'budget_create', module_id: created.id, name: name.value.trim(), period: 'weekly' }).catch(() => {});
          toast('Module added.');
          markSaved();
          await render();
        }, 'primary')));
  }

  function msGroups(groups) {
    const add = msText('', 'New point group name', 80);
    return el('div', { class: 'card' },
      el('h3', { text: 'Point groups' }),
      el('p', { class: 'muted', text: 'Combine modules into one total. A module can also form a group of its own.' }),
      el('div', { class: 'row-form' }, add, msButton('Add group', () => {
        if (!add.value.trim()) return toast('Give the group a name.');
        return msDo({ action: 'point_group_create', name: add.value.trim() }, 'Group added.');
      })),
      groups.map(g => {
        const name = msText(g.name, 'Group name', 80);
        return el('div', { class: 'row-form' }, name,
          msButton('Save', () => msDo({ action: 'point_group_update', id: g.id, name: name.value.trim() }, 'Group renamed.'), 'primary'),
          msButton('Delete', () => msDo({ action: 'point_group_delete', id: g.id }, 'Group removed.')));
      }));
  }

  function msBudget(b, categories, periods) {
    const name = msText(b.name, 'Budget name', 80);
    const period = msSelect([{ value: 'weekly', text: 'Weekly' }, { value: 'monthly', text: 'Monthly' }], b.period, 'Period');
    const cats = categories.filter(c => c.budget_id === b.id);
    const mine = periods.filter(p => p.budget_id === b.id).slice(0, 6);
    const catAdd = msText('', 'New category', 50);
    const start = el('input', { type: 'date', 'aria-label': 'Period start' });
    start.value = today();
    const amount = el('input', { inputmode: 'decimal', 'aria-label': 'Budget amount in dollars', placeholder: 'Amount $' });
    return el('div', { class: 'card budget-settings' },
      el('h3', { text: `Budget: ${b.name}` }),
      el('div', { class: 'row-form' }, name,
        msButton('Save name', () => msDo({ action: 'budget_update', id: b.id, name: name.value.trim() }, 'Budget renamed.'), 'primary'),
        period, msButton('Save period', () => msDo({ action: 'budget_update', id: b.id, period: period.value }, 'Period saved.'))),
      el('h4', { text: 'Categories' }),
      el('div', { class: 'row-form' }, catAdd, msButton('Add category', () => {
        if (!catAdd.value.trim()) return toast('Give the category a name.');
        return msDo({ action: 'budget_category_create', budget_id: b.id, name: catAdd.value.trim() }, 'Category added.');
      })),
      el('div', { class: 'budget-categories' }, cats.map(c => {
        const cname = msText(c.name, 'Category name', 50);
        return el('div', { class: 'row-form' }, cname,
          msButton('Save', () => msDo({ action: 'budget_category_update', id: c.id, name: cname.value.trim() }, 'Category saved.')),
          msButton('Remove', () => msDo({ action: 'budget_category_delete', id: c.id }, 'Category removed.')));
      })),
      el('h4', { text: 'Amounts by period' }),
      el('p', { class: 'muted', text: 'Each amount applies to the period that starts on the date you choose.' }),
      el('div', { class: 'row-form' }, start, amount, msButton('Set amount', () => {
        const cents = msCents(amount.value);
        if (cents === null) return toast('Enter an amount like 150 or 150.50.');
        return msDo({ action: 'budget_period_set', budget_id: b.id, period_start: start.value, amount_cents: cents }, 'Amount saved.');
      })),
      mine.map(p => el('p', { class: 'muted', text: `${p.period_start}: $${(p.amount_cents / 100).toFixed(2)}` })),
      el('div', { class: 'row-form' }, (() => {
        const button = msButton('Delete budget', () => msDeleteBudget(b, button), 'danger');
        button.setAttribute('aria-label', `Permanently delete budget ${b.name}`);
        return button;
      })());
  }

  // Categories for one goals module. Goals in this module pick from these.
  function msGoalsModule(m, categories) {
    const mine = categories.filter(c => c.module_id === m.id);
    const add = msText('', 'New goal category', 50);
    const moduleName = msText(m.name, 'Module name', 80);
    return el('div', { class: 'card goals-settings' },
      el('h3', { text: `Goals: ${m.name}` }),
      el('div', { class: 'row-form' }, moduleName,
        msButton('Save name', () => msDo({ action: 'module_update', id: m.id, name: moduleName.value.trim() }, 'Module renamed.'), 'primary')),
      el('h4', { text: 'Categories' }),
      el('p', { class: 'muted', text: 'Group goals by area, such as Intellectual, Social, or Spiritual. Goals are assigned to a category in Plan.' }),
      el('div', { class: 'row-form' }, add, msButton('Add category', () => {
        if (!add.value.trim()) return toast('Give the category a name.');
        return msDo({ action: 'goal_category_create', module_id: m.id, name: add.value.trim() }, 'Category added.');
      })),
      mine.map(c => {
        const name = msText(c.name, 'Category name', 50);
        return el('div', { class: 'row-form' }, name,
          msButton('Save', () => msDo({ action: 'goal_category_update', id: c.id, name: name.value.trim() }, 'Category saved.')),
          msButton('Remove', () => msDo({ action: 'goal_category_delete', id: c.id }, 'Category removed.')));
      }),
      el('div', { class: 'row-form' }, msDeleteButton(m)));
  }

  // Check-in items are encrypted (labels and details), so the label is encrypted before it is sent.
  function msCheckinModule(m, items) {
    const name = msText(m.name, 'Module name', 80);
    const add = msText('', 'New check-in', 255);
    const addPoints = msNumber('', 'Points');
    return el('div', { class: 'card checkin-settings' },
      el('h3', { text: m.name }),
      el('div', { class: 'row-form' }, name,
        msButton('Save name', () => msDo({ action: 'module_update', id: m.id, name: name.value.trim() }, 'Module renamed.'), 'primary'), msDeleteButton(m)),
      el('div', { class: 'row-form' }, add, addPoints, msButton('Add check-in', async () => {
        if (!add.value.trim()) return toast('Give the check-in a name.');
        const value = await encryptText(add.value.trim());
        return msDo({ action: 'checkin_create', module_id: m.id, label: value, points: msNullableInt(addPoints.value) }, 'Check-in added.');
      })),
      items.filter(i => i.module_id === m.id).map(i => {
        const label = msText(i.label, 'Check-in label', 255);
        const points = msNumber(i.points ?? '', 'Points');
        return el('div', { class: 'row-form' }, label, points,
          msButton('Save', async () => {
            const value = await encryptText(label.value.trim());
            return msDo({ action: 'checkin_update', id: i.id, label: value, points: msNullableInt(points.value) }, 'Check-in saved.');
          }),
          msButton(i.active ? 'Hide' : 'Show', () => msDo({ action: 'checkin_update', id: i.id, active: !i.active }, 'Check-in updated.')));
      }));
  }

  function msPointRules(m, rules) {
    const pattern = msText('', 'Text in task', 100);
    const pts = msNumber('', 'Points');
    return el('div', { class: 'card' },
      el('h3', { text: `Point rules: ${m.name}` }),
      el('p', { class: 'muted', text: 'Tasks whose title contains this text get these points automatically. Titles are matched in your browser.' }),
      rules.filter(r => r.module_id === m.id).map(r =>
        el('div', { class: 'row-form' }, el('span', { text: `"${r.pattern}" · ${r.points} pts` }),
          msButton('Remove', () => msDo({ action: 'task_rule_delete', id: r.id }, 'Rule removed.')))),
      el('div', { class: 'row-form' }, pattern, pts, msButton('Add rule', () => {
        if (!pattern.value.trim() || pts.value === '') return toast('Enter the text and its points.');
        return msDo({ action: 'task_rule_set', module_id: m.id, pattern: pattern.value.trim(), points: Number(pts.value) }, 'Rule added.');
      })));
  }

  // Entry point: called by renderSettings. Returns one DOM node for the Modules panel.
  window.buildModuleSettingsPanel = async function () {
    let data;
    try {
      data = await moduleFetch('settings');
    } catch (error) {
      return el('p', { class: 'muted', text: 'Modules could not be loaded. Check your connection and try again.' });
    }
    const modules = data.modules;
    const byType = type => modules.filter(m => m.type === type);
    return el('div', { class: 'module-settings' },
      msAddModule(),
      el('div', { class: 'card' }, el('h3', { text: 'Your modules' }),
        modules.length ? modules.map(m => msModuleRow(m, data.point_groups)) : el('p', { class: 'muted', text: 'No modules yet.' })),
      msGroups(data.point_groups),
      byType('budget').map(b => msBudget(b, data.budget_categories, data.budget_periods)),
      byType('goals').map(m => msGoalsModule(m, data.goal_categories)),
      byType('checkin').map(m => msCheckinModule(m, data.checkin_items)),
      byType('tasks').map(m => msPointRules(m, data.task_rules)));
  };

  // ----- Task Modules -----
  function msTaskModule(m, groups, rules) {
    const name = msText(m.name, 'Module name', 80);
    const pointsOn = el('input', { type: 'checkbox', 'aria-label': 'Use points' });
    pointsOn.checked = !!m.settings.points_enabled;
    const showDayProgress = el('input', { type: 'checkbox', 'aria-label': 'Show grouped points in the Day summary' });
    showDayProgress.checked = m.settings.show_day_progress === true;
    const datesOn = el('input', { type: 'checkbox', 'aria-label': 'Use due dates and repeats' });
    datesOn.checked = m.settings.dates_enabled !== false;
    const pointsDefault = msNumber(m.settings.points_default ?? 0, 'Default points');
    const group = msSelect([{ value: '', text: 'No point group' }, ...groups.map(g => ({ value: String(g.id), text: g.name }))],
      m.point_group_id == null ? '' : String(m.point_group_id), 'Point group');
    const pointRules = rules.filter(r => r.module_id === m.id);
    const pattern = msText('', 'Text in task', 100);
    const pts = msNumber('', 'Points');
    return el('div', { class: 'card task-module-settings' },
      el('h3', { text: m.name }),
      el('div', { class: 'row-form' }, name,
        msButton('Save', () => msDo({ action: 'module_update', id: m.id, name: name.value.trim(),
          settings: { ...m.settings, points_enabled: pointsOn.checked, points_default: Number(pointsDefault.value || 0), dates_enabled: datesOn.checked,
            show_day_progress: showDayProgress.checked },
          point_group_id: group.value === '' ? null : Number(group.value) }, 'Task module saved.'), 'primary')),
      el('label', { class: 'check-row' }, pointsOn, ' Use points'),
      el('label', { class: 'check-row' }, showDayProgress, ' Show grouped progress in the Day summary'),
      el('p', { class: 'muted', text: 'Assign this module to a point group to show its combined daily progress.' }),
      el('label', {}, 'Default points ', pointsDefault),
      el('label', { class: 'check-row' }, datesOn, ' Use due dates and repeats (off makes a list with no points and no dates, like a shopping list)'),
      el('label', {}, 'Point group ', group),
      el('h4', { text: 'Point rules' }),
      el('p', { class: 'muted', text: 'A task whose title contains this text gets these points automatically.' }),
      el('div', { class: 'row-form' }, pattern, pts, msButton('Add rule', () => {
        if (!pattern.value.trim() || pts.value === '') return toast('Enter the text and its points.');
        return msDo({ action: 'task_rule_set', module_id: m.id, pattern: pattern.value.trim(), points: Number(pts.value) }, 'Rule added.');
      })),
      pointRules.map(r => el('div', { class: 'row-form task-rule-row' }, el('span', { text: `"${r.pattern}" · ${r.points} pts` }),
        msButton('Remove', () => msDo({ action: 'task_rule_delete', id: r.id }, 'Rule removed.'), 'task-rule-remove'))),
      el('div', { class: 'row-form' }, msDeleteButton(m)));
  }

  function msAddTaskModule() {
    const name = msText('', 'New task module name', 80);
    const points = el('input', { type: 'checkbox', 'aria-label': 'Use points' });
    points.checked = true;
    const dates = el('input', { type: 'checkbox', 'aria-label': 'Use due dates and repeats' });
    dates.checked = true;
    return el('div', { class: 'card' }, el('h3', { text: 'Add a task module' }),
      el('div', { class: 'row-form' }, name,
        el('label', { class: 'check-row' }, points, ' Use points'),
        el('label', { class: 'check-row' }, dates, ' Use due dates and repeats'),
        msButton('Add task module', async () => {
          if (!name.value.trim()) return toast('Give the module a name.');
          await msDo({ action: 'module_create', type: 'tasks', name: name.value.trim(),
            settings: { points_enabled: points.checked, points_default: 0, dates_enabled: dates.checked } }, 'Task module added.');
        }, 'primary')));
  }

  function msAddCheckinModule() {
    const name = msText('', 'New check-in module name', 80);
    return el('div', { class: 'card' }, el('h3', { text: 'Add a check-in module' }),
      el('div', { class: 'row-form' }, name, msButton('Add check-in module', () => {
        if (!name.value.trim()) return toast('Give the module a name.');
        return msDo({ action: 'module_create', type: 'checkin', name: name.value.trim(), settings: { points_enabled: true } }, 'Check-in module added.');
      }, 'primary')));
  }

  // ----- Budgets -----
  function msAddBudget() {
    const name = msText('', 'New budget name', 80);
    const period = msSelect([{ value: 'weekly', text: 'Weekly' }, { value: 'monthly', text: 'Monthly' }], 'weekly', 'Period');
    return el('div', { class: 'card' }, el('h3', { text: 'Add a budget' }),
      el('p', { class: 'muted', text: 'Each budget starts with Food, Rent, Transportation, and Other. Edit its categories below.' }),
      el('div', { class: 'row-form' }, name, period, msButton('Add budget', async () => {
        const text = name.value.trim();
        if (!text) return toast('Give the budget a name.');
        try {
          const created = await msWrite({ action: 'module_create', type: 'budget', name: text });
          await msWrite({ action: 'budget_create', module_id: created.id, name: text, period: period.value });
          toast('Budget added.');
          markSaved();
          await render();
        } catch (error) {
          toast(error.message || 'The budget could not be added.');
        }
      }, 'primary')));
  }

  // ----- Goals -----
  function msAddGoalModule() {
    const name = msText('', 'New goals module name', 80);
    return el('div', { class: 'card' }, el('h3', { text: 'Add a goals module' }),
      el('div', { class: 'row-form' }, name, msButton('Add goals module', () => {
        if (!name.value.trim()) return toast('Give the module a name.');
        return msDo({ action: 'module_create', type: 'goals', name: name.value.trim() }, 'Goals module added.');
      }, 'primary')));
  }

  // Entries for the Day and Plan layout settings: one per active module.
  window.buildModuleLayoutEntries = async function () {
    try {
      const data = await moduleFetch('settings');
      return data.modules.filter(m => m.active && m.type !== 'lms').map(m => ({
        key: `mod-${m.id}`, label: m.name,
        dayLayout: m.settings?.layout_day === 'list' ? 'list' : m.settings?.layout_day === 'card' ? 'modules' : 'default',
        planLayout: m.settings?.layout_plan === 'list' ? 'list' : m.settings?.layout_plan === 'card' ? 'modules' : 'default',
      }));
    } catch (error) {
      return [];
    }
  };

  // Data measures for one module: shown in its card in Task Modules, Budgets, or Goals.
  function msMeasures(m) {
    const defs = m ? (window.MODULE_DATA_MEASURES || {})[m.type] || [] : [];
    if (!defs.length) return null;
    const chosen = Array.isArray(m.settings.data_measures) ? m.settings.data_measures : defs.map(([key]) => key);
    const boxes = defs.map(([key, label]) => {
      const box = el('input', { type: 'checkbox', 'aria-label': label });
      box.checked = chosen.includes(key);
      return { key, box, label };
    });
    return inlinePanel('Data measures', [
      el('p', { class: 'muted', text: 'Choose what this module shows on the Data tab.' }),
      boxes.map(x => el('label', { class: 'check-row' }, x.box, ` ${x.label}`)),
      msButton('Save measures', () => msDo({ action: 'module_update', id: m.id,
        settings: { ...m.settings, data_measures: boxes.filter(x => x.box.checked).map(x => x.key) } }, 'Measures saved.'), 'link')],
      { className: 'measure-picker', closeLabel: 'Hide data measures' });
  }

  // Panels for Task Modules, Budgets, and Goals in Settings.
  window.buildModuleSettingsPanels = async function (selected) {
    let data;
    try { data = await moduleFetch('settings'); } catch (error) {
      return { tasks: null, budgets: null, goals: null };
    }
    const tasksMods = data.modules.filter(m => m.type === 'tasks');
    const checkinMods = data.modules.filter(m => m.type === 'checkin');
    const budgetList = data.budgets;
    const goalMods = data.modules.filter(m => m.type === 'goals');
    return {
      taskSummary: `${plural(tasksMods.length, 'task module')}${checkinMods.length ? ` · ${plural(checkinMods.length, 'check-in module')}` : ''}`,
      budgetSummary: budgetList.length ? plural(budgetList.length, 'budget') : 'No budgets yet',
      goalSummary: plural(goalMods.length, 'goals module'),
      tasks: selected === 'tasks' ? el('div', { class: 'module-settings' },
        msAddTaskModule(),
        msGroups(data.point_groups),
        tasksMods.map(m => el('div', {}, msTaskModule(m, data.point_groups, data.task_rules), msMeasures(m))),
        el('h2', { text: 'Check-in modules' }),
        msAddCheckinModule(),
        checkinMods.map(m => el('div', {}, msCheckinModule(m, data.checkin_items), msMeasures(m)))) : null,
      budgets: selected === 'budgets' ? el('div', { class: 'module-settings' },
        msAddBudget(),
        data.modules.filter(m => m.type === 'budget' && !budgetList.some(b => b.module_id === m.id)).map(m => el('section', { class: 'card' }, el('h3', { text: m.name }), msDeleteButton(m))),
        budgetList.map(b => el('div', {}, msBudget(b, data.budget_categories, data.budget_periods),
          msMeasures(data.modules.find(x => x.id === b.module_id))))) : null,
      goals: selected === 'goals' ? el('div', { class: 'module-settings' },
        msAddGoalModule(),
        goalMods.map(m => el('div', {}, msGoalsModule(m, data.goal_categories), msMeasures(m)))) : null,
    };
  };
})();
