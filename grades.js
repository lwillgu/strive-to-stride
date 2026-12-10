(() => {
  const DEFAULT_SCALE = [
    ['A', 90, 4], ['A-', 87, 3.7], ['B+', 83, 3.3], ['B', 80, 3], ['B-', 77, 2.7],
    ['C+', 73, 2.3], ['C', 70, 2], ['C-', 67, 1.7], ['D+', 63, 1.3], ['D', 60, 1], ['D-', 57, 0.7], ['F', 0, 0],
  ].map(([letter, min_percent, points]) => ({ letter, min_percent, points }));
  let pageCache = null;
  let requestInFlight = null;
  window.invalidateGradesCache = () => { pageCache = null; };
  const todayKey = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };
  const scaleOrDefault = rows => Array.isArray(rows) && rows.length ? rows : DEFAULT_SCALE;
  async function api(body = null) {
    const options = body ? {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
    } : { credentials: 'same-origin', cache: 'no-store' };
    const url = body ? '/grades-api.php' : '/grades-api.php?view=grades';
    return fetch(url, options).then(handle);
  }
  async function fetchPage() {
    const key = todayKey();
    if (pageCache?.day === key) return pageCache.data;
    if (requestInFlight) return requestInFlight;
    requestInFlight = api().then(data => {
      pageCache = { day: key, data };
      return data;
    }).finally(() => { requestInFlight = null; });
    return requestInFlight;
  }
  function scaleRows(scale) { return scaleOrDefault(scale).map(row => ({ letter: String(row.letter || '').toUpperCase(), min_percent: Number(row.min_percent), points: Number(row.points) })); }
  function coursePercent(course) {
    const val = course.source === 'manual' ? course.manual_score : course.current_score;
    return val == null || !Number.isFinite(Number(val)) ? null : Number(val);
  }
  function courseLetter(course) {
    if (course.source === 'manual' && course.manual_grade) return String(course.manual_grade).toUpperCase();
    return course.current_grade ? String(course.current_grade).toUpperCase() : '';
  }
  function letterForGpa(course, scale) {
    if (course.exclude_gpa) return null;
    const percent = coursePercent(course);
    if (percent !== null) {
      if (percent >= Number(course.a_cutoff ?? 90)) {
        const canvasLetter = course.source === 'canvas' ? courseLetter(course) : '';
        return /^A[+-]?$/.test(canvasLetter) && scale.some(row => row.letter === canvasLetter) ? canvasLetter : 'A';
      }
      const lowerBands = scale.filter(row => row.letter !== 'A').sort((a, b) => b.min_percent - a.min_percent);
      const band = lowerBands.find(row => percent >= row.min_percent);
      return band?.letter || null;
    }
    const letter = courseLetter(course);
    return scale.some(row => row.letter === letter) ? letter : null;
  }
  function gpaSummary(courses, scale) {
    const pointMap = new Map(scale.map(row => [row.letter, row.points]));
    let quality = 0, credits = 0, count = 0;
    for (const course of courses) {
      if (course.exclude_gpa) continue;
      const letter = letterForGpa(course, scale);
      const points = pointMap.get(letter);
      const hours = Number(course.credits);
      if (points == null || !Number.isFinite(hours) || hours <= 0) continue;
      quality += points * hours; credits += hours; count++;
    }
    return { gpa: credits ? quality / credits : null, credits, count };
  }
  function gradeLabel(course) {
    const percent = coursePercent(course);
    const letter = courseLetter(course);
    if (percent !== null && letter) return `${letter} · ${percent.toFixed(1)}%`;
    if (percent !== null) return `${percent.toFixed(1)}%`;
    if (letter) return letter;
    return 'No graded work yet';
  }
  function aStatus(course) {
    const percent = coursePercent(course);
    if (percent !== null) return percent >= Number(course.a_cutoff ?? 90) ? 'A threshold met' : `A at ${Number(course.a_cutoff ?? 90).toFixed(0)}%`;
    return /^A[+-]?$/.test(courseLetter(course)) ? 'A threshold met' : `A at ${Number(course.a_cutoff ?? 90).toFixed(0)}%`;
  }
  function updatedLabel(value) {
    if (!value) return 'Your current grades and GPA';
    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!match) return 'Canvas grades cached';
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    return `Canvas last updated ${date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}`;
  }
  function settingsSavePayload(form, scaleRowsList) {
    const rows = [...scaleRowsList.querySelectorAll('.grade-scale-row')].map(row => ({
      letter: row.querySelector('[data-grade-letter]').value.trim().toUpperCase(),
      min_percent: row.querySelector('[data-grade-min]').value,
      points: row.querySelector('[data-grade-points]').value,
    }));
    return {
      action: 'settings_save', enabled: form.querySelector('[name="grades-enabled"]').checked,
      canvas_url: form.querySelector('[name="canvas-url"]').value.trim(),
      canvas_token: form.querySelector('[name="canvas-token"]').value,
      clear_token: !!form.querySelector('[name="clear-token"]')?.checked,
      gpa_scale: rows,
    };
  }
  function makeScaleEditor(rows) {
    const list = el('div', { class: 'grade-scale-list' });
    const draw = () => {
      list.replaceChildren(...rows.map((row, index) => el('div', { class: 'grade-scale-row' },
        el('label', { class: 'grade-scale-letter' }, el('span', { text: 'Grade' }), el('input', { value: row.letter, maxlength: 2, 'data-grade-letter': '', 'aria-label': `Grade row ${index + 1}` })),
        el('label', {}, el('span', { text: 'Minimum %' }), el('input', { type: 'number', min: 0, max: 100, step: 0.1, value: row.min_percent, 'data-grade-min': '', 'aria-label': `Minimum percentage for ${row.letter}` })),
        el('label', {}, el('span', { text: 'GPA points' }), el('input', { type: 'number', min: 0, max: 5, step: 0.01, value: row.points, 'data-grade-points': '', 'aria-label': `GPA points for ${row.letter}` })),
        el('button', { type: 'button', class: 'link grade-scale-remove', text: 'Remove', onclick: () => { if (rows.length <= 2) return toast('Keep at least two grade rows'); rows.splice(index, 1); draw(); } }))));
    };
    draw();
    return { list, add: () => { rows.push({ letter: '', min_percent: 0, points: 0 }); draw(); } };
  }
  function invalidateAndRenderSettings() {
    pageCache = null;
    invalidateViews();
    render();
  }
  window.buildGradesSettingsPanel = function (settings) {
    const cfg = settings || {};
    const form = el('form', { class: 'card grades-settings-card', onsubmit: async event => {
      event.preventDefault();
      try {
        const payload = settingsSavePayload(form, editor.list);
        const result = await api(payload);
        form.querySelector('[name="canvas-token"]').value = '';
        toast('Grade settings saved');
        setGradesNavigation(!!result.enabled);
        invalidateAndRenderSettings();
      } catch (error) { toast(error.message || 'Could not save grade settings'); }
    } },
      el('h2', { text: 'Grades and GPA' }),
      el('p', { class: 'muted', text: 'Canvas updates are attempted once per day the first time you open Grades. The app shows saved results when you switch tabs.' }),
      el('label', { class: 'ios-setting-row' }, el('span', {}, el('strong', { text: 'Enable Grades tab' }), el('small', { text: 'Turn off to hide the tab and stop Canvas updates.' })), el('input', { type: 'checkbox', name: 'grades-enabled', checked: !!cfg.enabled })),
      el('label', { class: 'field' }, 'Canvas school URL', el('input', { name: 'canvas-url', type: 'url', inputmode: 'url', autocomplete: 'url', placeholder: 'https://school.instructure.com', value: cfg.canvas_url || '' })),
      el('label', { class: 'field' }, 'Canvas API key', el('input', { name: 'canvas-token', type: 'password', autocomplete: 'new-password', placeholder: cfg.token_configured ? 'Saved securely; enter a new key to replace it' : 'Optional — manual courses work without a key' })),
      cfg.token_configured ? el('label', { class: 'grades-clear-key' }, el('input', { type: 'checkbox', name: 'clear-token' }), 'Remove saved Canvas API key') : null,
      el('p', { class: 'muted small', text: 'The API key is encrypted on the server and is never sent back to the browser. To enable secure storage, add a private 64-character grades_token_key to the server config.php.' }),
      el('h3', { text: 'School GPA scale' }),
      el('p', { class: 'muted', text: 'Set minimum percentages and quality points to match your school. Course A thresholds can be adjusted separately in Grades.' }));
    const editor = makeScaleEditor(scaleRows(cfg.gpa_scale));
    form.append(editor.list,
      el('div', { class: 'grade-settings-actions' },
        el('button', { type: 'button', class: 'link', text: 'Add grade row', onclick: editor.add }),
        el('button', { type: 'submit', class: 'primary', text: 'Save grade settings' })));
    return form;
  };
  async function saveCourse(body) {
    try {
      await api(body);
      pageCache = null;
      await renderGradesScreen(renderEpoch);
      toast('Course saved');
    } catch (error) { toast(error.message || 'Could not save course'); }
  }
  function courseCard(course, scale) {
    const cutoff = el('input', { type: 'number', min: 0, max: 100, step: 0.5, value: course.a_cutoff ?? 90, 'aria-label': `A threshold for ${course.name}` });
    const credits = el('input', { type: 'number', min: 0.25, max: 30, step: 0.25, value: course.credits ?? 3, 'aria-label': `Credit hours for ${course.name}` });
    const exclude = el('input', { type: 'checkbox', checked: !!course.exclude_gpa, 'aria-label': `Exclude ${course.name} from GPA` });
    const percent = coursePercent(course);
    return el('article', { class: 'card grades-course' },
      el('div', { class: 'grades-course-heading' }, el('div', {}, el('h2', { text: course.name }), el('p', { class: 'muted', text: course.source === 'canvas' ? 'Canvas course' : 'Manual course' })),
        el('div', { class: 'grades-current' }, el('strong', { text: gradeLabel(course) }), el('span', { class: 'grade-pill', text: aStatus(course) }))),
      el('div', { class: 'grades-course-controls' },
        el('label', {}, el('span', { text: 'A threshold %' }), cutoff),
        el('label', {}, el('span', { text: 'Credits' }), credits),
        el('label', { class: 'grades-exclude' }, exclude, 'Exclude from GPA'),
        el('button', { type: 'button', class: 'primary', text: 'Save', onclick: () => saveCourse({ action: 'course_update', id: course.id, a_cutoff: cutoff.value, credits: credits.value, exclude_gpa: exclude.checked }) })),
      course.source === 'manual' ? el('button', { type: 'button', class: 'link grades-delete-course', text: 'Remove course', onclick: async () => {
        if (!confirm(`Remove ${course.name}?`)) return;
        try { await api({ action: 'course_delete', id: course.id }); pageCache = null; await renderGradesScreen(renderEpoch); } catch (error) { toast(error.message); }
      } }) : null,
      percent !== null && !scale.some(row => row.letter === courseLetter(course)) ? el('p', { class: 'muted small', text: 'GPA uses your percentage scale and this course’s A threshold.' }) : null);
  }
  window.renderGradesScreen = async function (epoch) {
    const existing = pageCache?.day === todayKey() ? pageCache.data : null;
    replaceContent(viewHeading('Grades', updatedLabel(existing?.last_synced_at)));
    let data;
    try { data = await fetchPage(); }
    catch (error) { if (epoch === renderEpoch) replaceContent(viewHeading('Grades', 'Your current grades and GPA'), el('section', { class: 'card', text: error.message || 'Could not load grades.' })); return; }
    if (epoch !== renderEpoch || S.view !== 'grades') return;
    setGradesNavigation(!!data.enabled);
    if (!data.enabled) {
      replaceContent(viewHeading('Grades', 'Grades tracking is turned off'), el('section', { class: 'card' },
        el('p', { class: 'muted', text: 'Enable the Grades feature in Settings → Grades to view courses here.' }),
        el('button', { class: 'primary', text: 'Open Grades settings', onclick: () => { S.view = 'settings'; S.settingsModule = 'grades'; render(); } })));
      return;
    }
    const courses = Array.isArray(data.courses) ? data.courses : [];
    const scale = scaleRows(data.gpa_scale);
    const summary = gpaSummary(courses, scale);
    const addName = el('input', { maxlength: 160, placeholder: 'Course name', required: true, 'aria-label': 'Course name' });
    const addGrade = el('input', { placeholder: 'Grade, e.g. 92 or B+', required: true, 'aria-label': 'Current grade as a percentage or letter' });
    const addCredits = el('input', { type: 'number', min: 0.25, max: 30, step: 0.25, value: '3', required: true, 'aria-label': 'Credits' });
    const manualForm = el('form', { class: 'row-form grades-manual-form', onsubmit: async event => {
      event.preventDefault();
      await saveCourse({ action: 'course_add', name: addName.value.trim(), grade: addGrade.value.trim(), credits: addCredits.value });
    } }, addName, addGrade, addCredits, el('button', { class: 'primary', text: 'Add course' }));
    const canvasCount = courses.filter(course => course.source === 'canvas').length;
    const statusCard = data.refresh_error ? el('div', { class: 'grades-error', role: 'status', text: `Canvas could not update today. Showing saved grades. ${data.refresh_error}` }) : null;
    const courseCards = courses.map(course => courseCard(course, scale));
    replaceContent(
      viewHeading('Grades', updatedLabel(data.last_synced_at)),
      statusCard,
      el('section', { class: 'card grades-summary' }, el('div', {}, el('p', { class: 'eyebrow', text: 'CREDIT-WEIGHTED GPA' }),
        el('strong', { class: 'grades-gpa', text: summary.gpa === null ? '—' : summary.gpa.toFixed(2) }),
        el('p', { class: 'muted', text: summary.count ? `${summary.count} graded ${summary.count === 1 ? 'course' : 'courses'} · ${summary.credits.toFixed(1)} credits` : 'Add a grade or connect Canvas to calculate GPA.' })),
        el('p', { class: 'muted', text: `${canvasCount} Canvas ${canvasCount === 1 ? 'course' : 'courses'} · updates at most once per day` })),
      courses.length ? el('div', { class: 'grades-course-list' }, courseCards) : el('section', { class: 'card muted', text: data.token_configured ? 'No active Canvas courses with grades were returned yet.' : 'Connect Canvas in Settings → Grades, or add a course manually below.' }),
      el('section', { class: 'card grades-manual' }, el('h2', { text: 'Add a course manually' }),
        el('p', { class: 'muted', text: 'Use this for classes outside Canvas. Enter a percentage or letter grade.' }), manualForm));
  };
})();
