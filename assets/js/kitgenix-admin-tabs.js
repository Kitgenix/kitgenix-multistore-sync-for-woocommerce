/* Kitgenix Admin UI – Shared topbar, tabs, search, section nav, save bar
   and dependent-setting controller.

   Source of truth: _kitgenix-shared/assets/js/kitgenix-admin-tabs.js. Every
   plugin ships a copy made by _kitgenix-shared/sync.sh – edit the shared
   copy, never a plugin's copy, then run the sync script.
*/

(function () {
  'use strict';

  window.KitgenixAdminUI = window.KitgenixAdminUI || {};
  if (window.KitgenixAdminUI.tabsReady) return;
  window.KitgenixAdminUI.tabsReady = true;

  // Translated strings, printed before this script by the shared Kitgenix
  // PHP (see kitgenix_hub_admin_ui_l10n()); English fallbacks otherwise.
  function t(key, fallback) {
    var l10n = window.KitgenixAdminUIL10n || {};
    return typeof l10n[key] === 'string' && l10n[key] ? l10n[key] : fallback;
  }

  function toArray(list) {
    return Array.prototype.slice.call(list || []);
  }

  function getHashTab() {
    var h = window.location && window.location.hash ? String(window.location.hash) : '';
    var m = h.match(/^#kitgenix-tab-([a-z0-9\-]+)$/i);
    return m && m[1] ? m[1] : '';
  }

  function getQueryTab() {
    try {
      return (new URL(window.location.href)).searchParams.get('tab') || '';
    } catch (_e) {
      return '';
    }
  }

  // data-kitgenix-tab-aliases="old:new,older:new" on the app root lets links,
  // bookmarks and docs that point at a renamed or merged tab still land on
  // the right place.
  function resolveTabAlias(root, tab) {
    if (!tab || !root) return tab;
    var raw = root.getAttribute('data-kitgenix-tab-aliases') || '';
    if (!raw) return tab;
    var pairs = raw.split(',');
    for (var i = 0; i < pairs.length; i++) {
      var bits = pairs[i].split(':');
      if (bits.length === 2 && bits[0].trim() === tab) return bits[1].trim();
    }
    return tab;
  }

  /* ─────────────────────────────────────
     SECTION NAV ("On this page")
     Lists the headed cards of the active tab so long tabs can be jumped
     around instead of scrolled through. Only shown when a tab has three or
     more sections. Opt a card out with data-kitgenix-section-nav="off", or a
     whole page with data-kitgenix-section-nav="off" on the app root.
  ───────────────────────────────────── */
  function sectionHeading(card) {
    var h = card.querySelector(
      ':scope > .kitgenix-card-head h2, :scope > .kitgenix-card-head h3, ' +
      ':scope > .kitgenix-collapsible-trigger .kitgenix-collapsible-title, ' +
      ':scope > .kitgenix-card-body > h2, :scope > h2, :scope > .kitgenix-support-subheading'
    );
    if (!h) return '';
    return String(h.textContent || '').replace(/\s+/g, ' ').trim();
  }

  function isShown(el) {
    if (!el) return false;
    if (el.hidden || el.getAttribute('aria-hidden') === 'true') return false;
    return el.offsetParent !== null || el.getClientRects().length > 0;
  }

  function collectSections(root, tab) {
    var out = [];
    var panels = toArray(root.querySelectorAll('[data-kitgenix-tab-panel]')).filter(function (p) {
      return (p.getAttribute('data-kitgenix-tab-panel') || '') === tab;
    });
    panels.forEach(function (panel) {
      var cards = panel.classList.contains('kitgenix-card') ? [panel] : toArray(panel.querySelectorAll('.kitgenix-card'));
      cards.forEach(function (card) {
        if (card.closest('.kitgenix-modal, .kitgenix-settings-sidebar, [data-kitgenix-section-nav="off"]')) return;
        if (card.parentElement && card.parentElement.closest('.kitgenix-card') && card.parentElement.closest('.kitgenix-card') !== card) return;
        if (!isShown(card)) return;
        var label = sectionHeading(card);
        if (!label) return;
        out.push({ el: card, label: label });
      });
    });
    return out;
  }

  function initSectionNav(root) {
    var layout = root.querySelector('.kitgenix-settings-layout');
    if (!layout || root.getAttribute('data-kitgenix-section-nav') === 'off') return function () {};

    var nav = document.createElement('nav');
    nav.className = 'kitgenix-section-nav';
    nav.setAttribute('aria-label', t('onThisPage', 'On this page'));
    nav.hidden = true;
    nav.innerHTML = '<p class="kitgenix-section-nav-title"></p><ul class="kitgenix-section-nav-list"></ul>';
    nav.querySelector('.kitgenix-section-nav-title').textContent = t('onThisPage', 'On this page');
    layout.insertBefore(nav, layout.firstChild);
    var list = nav.querySelector('ul');
    var sections = [];
    var ticking = false;

    function offset() {
      var v = parseFloat(getComputedStyle(root).getPropertyValue('--kitgenix-sticky-offset'));
      return (isNaN(v) ? 96 : v) + 8;
    }

    function spy() {
      ticking = false;
      if (!sections.length) return;
      var limit = offset();
      var current = sections[0];
      for (var i = 0; i < sections.length; i++) {
        if (sections[i].el.getBoundingClientRect().top - limit <= 0) current = sections[i];
      }
      // At the very bottom of the page the last short sections can never
      // reach the top; treat the last one as current there.
      if ((window.innerHeight + window.scrollY) >= (document.documentElement.scrollHeight - 4)) {
        current = sections[sections.length - 1];
      }
      sections.forEach(function (s) {
        s.link.classList.toggle('is-active', s === current);
        if (s === current) s.link.setAttribute('aria-current', 'true');
        else s.link.removeAttribute('aria-current');
      });
    }

    window.addEventListener('scroll', function () {
      if (!ticking) {
        ticking = true;
        window.requestAnimationFrame(spy);
      }
    }, { passive: true });

    function rebuild(tab) {
      var found = collectSections(root, tab);
      list.innerHTML = '';
      sections = [];
      if (found.length < 3) {
        nav.hidden = true;
        layout.classList.remove('kitgenix-has-section-nav');
        return;
      }
      found.forEach(function (s, i) {
        if (!s.el.id) s.el.id = 'kitgenix-section-' + tab + '-' + (i + 1);
        var li = document.createElement('li');
        var a = document.createElement('a');
        a.className = 'kitgenix-section-nav-link';
        a.href = '#' + s.el.id;
        a.textContent = s.label;
        a.addEventListener('click', function (e) {
          e.preventDefault();
          try {
            s.el.scrollIntoView({ behavior: 'smooth', block: 'start' });
          } catch (_e) {
            s.el.scrollIntoView();
          }
          var focusTarget = s.el.querySelector('.kitgenix-collapsible-trigger, h2, h3');
          if (focusTarget) {
            if (!focusTarget.hasAttribute('tabindex') && focusTarget.tagName !== 'BUTTON') focusTarget.setAttribute('tabindex', '-1');
            try { focusTarget.focus({ preventScroll: true }); } catch (_e2) {}
          }
        });
        li.appendChild(a);
        list.appendChild(li);
        sections.push({ el: s.el, link: a });
      });
      nav.hidden = false;
      layout.classList.add('kitgenix-has-section-nav');
      spy();
    }

    return rebuild;
  }

  /* ─────────────────────────────────────
     SAVE DOCK + UNSAVED CHANGES
     Settings forms (any form posting to options.php, plus any form marked
     data-kitgenix-savebar) keep their own Save button at the very bottom,
     untouched. Once something changes, a small "Unsaved changes" dock with
     Save and Discard slides in at the side of the screen; it steps aside
     while the form's own Save row is on screen. Leaving the page with
     unsaved changes asks first. Opt a form out with
     data-kitgenix-savebar="off".
  ───────────────────────────────────── */
  var dirtyForms = [];
  var submittingForm = null;

  function serializeForm(form) {
    var parts = [];
    try {
      toArray(form.elements).forEach(function (el) {
        if (!el.name || el.disabled) return;
        var type = (el.type || '').toLowerCase();
        if (type === 'file' || type === 'submit' || type === 'button' || type === 'reset') return;
        if ((type === 'checkbox' || type === 'radio') && !el.checked) return;
        if (el.tagName === 'SELECT' && el.multiple) {
          toArray(el.options).forEach(function (o) { if (o.selected) parts.push(el.name + '=' + o.value); });
          return;
        }
        parts.push(el.name + '=' + el.value);
      });
    } catch (_e) {}
    return parts.join('&');
  }

  function isMeaningful(el) {
    if (!el || !el.matches) return false;
    if (el.matches('input[type="hidden"], script, style, template')) return false;
    if (el.querySelector && el.querySelector('input:not([type="hidden"]), select, textarea, button')) return true;
    return String(el.textContent || '').trim() !== '';
  }

  function findSubmitButton(form) {
    var explicit = form.querySelector('[data-kitgenix-savebar-row]');
    var scope = explicit || form;
    var submits = toArray(scope.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])')).filter(function (b) {
      return !b.closest('.kitgenix-modal, .kitgenix-card-head-actions');
    });
    if (!submits.length) return null;
    var last = submits[submits.length - 1];
    var row = explicit || last.closest('p.submit, .submit, [class*="save-row"], .kitgenix-button-group') || last.parentElement;
    if (!row || row === form || !form.contains(row)) return null;

    // Only the form's closing Save qualifies: nothing that matters may follow
    // it, at its own level or at any wrapper level up to the form. This keeps
    // the dock from ever triggering an action button that sits mid-form.
    if (!explicit) {
      var node = row;
      while (node && node !== form) {
        var after = node.nextElementSibling;
        while (after) {
          if (isMeaningful(after)) return null;
          after = after.nextElementSibling;
        }
        node = node.parentElement;
      }
    }
    return { button: last, row: row };
  }

  function getDockStack(form) {
    // Mounted inside the admin app wrapper so the dock inherits its colours
    // and follows the light/dark toggle live.
    var host = form.closest('.kitgenix-admin-app') || document.body;
    var stack = host.querySelector(':scope > .kitgenix-save-dock-stack');
    if (stack) return stack;
    stack = document.createElement('div');
    stack.className = 'kitgenix-save-dock-stack';
    host.appendChild(stack);
    return stack;
  }

  function submitWith(form, button) {
    submittingForm = form;
    if (typeof form.requestSubmit === 'function') {
      try { form.requestSubmit(button); return; } catch (_e) {}
    }
    button.click();
  }

  function initSaveBars(root) {
    var forms = toArray(root.querySelectorAll('form[action="options.php"], form[action$="/options.php"], form[data-kitgenix-savebar]')).filter(function (f) {
      return f.getAttribute('data-kitgenix-savebar') !== 'off' && !f.closest('.kitgenix-modal');
    });

    forms.forEach(function (form) {
      if (form.getAttribute('data-kitgenix-savebar-ready') === '1') return;
      var found = findSubmitButton(form);
      if (!found) return;
      form.setAttribute('data-kitgenix-savebar-ready', '1');
      var row = found.row;
      var saveButton = found.button;
      row.classList.add('kitgenix-save-row');

      // Quiet status next to the bottom Save button (plain text, no box).
      var rowStatus = document.createElement('span');
      rowStatus.className = 'kitgenix-save-row-status';
      rowStatus.hidden = true;
      rowStatus.textContent = t('unsaved', 'You have unsaved changes');
      row.appendChild(rowStatus);

      // Floating dock at the side of the screen.
      var dock = document.createElement('div');
      dock.className = 'kitgenix-save-dock';
      dock.setAttribute('role', 'region');
      dock.setAttribute('aria-label', t('unsaved', 'You have unsaved changes'));
      dock.hidden = true;

      var status = document.createElement('span');
      status.className = 'kitgenix-save-dock-status';
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');

      var actions = document.createElement('span');
      actions.className = 'kitgenix-save-dock-actions';

      var discard = document.createElement('button');
      discard.type = 'button';
      discard.className = 'button-link kitgenix-save-dock-discard';
      discard.textContent = t('discard', 'Discard changes');

      var save = document.createElement('button');
      save.type = 'button';
      save.className = 'button button-primary kitgenix-save-dock-save';
      save.textContent = t('save', 'Save changes');

      actions.appendChild(discard);
      actions.appendChild(save);
      dock.appendChild(status);
      dock.appendChild(actions);
      getDockStack(form).appendChild(dock);

      var dirty = false;
      var rowInView = false;

      function render() {
        dock.hidden = !dirty || rowInView;
        rowStatus.hidden = !dirty;
        row.classList.toggle('is-dirty', dirty);
        status.textContent = dirty ? t('unsaved', 'You have unsaved changes') : '';
      }

      if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (entries) {
          entries.forEach(function (entry) { rowInView = entry.isIntersecting; });
          render();
        });
        io.observe(row);
      }

      var snapshot = null;
      function takeSnapshot() {
        if (snapshot === null) snapshot = serializeForm(form);
      }
      // Snapshot just before the first user interaction rather than on load,
      // so fields that other scripts fill in after page load never count as
      // unsaved changes.
      ['pointerdown', 'keydown', 'focusin'].forEach(function (ev) {
        form.addEventListener(ev, takeSnapshot, true);
      });

      function check() {
        if (snapshot === null) return;
        dirty = serializeForm(form) !== snapshot;
        var idx = dirtyForms.indexOf(form);
        if (dirty && idx === -1) dirtyForms.push(form);
        if (!dirty && idx !== -1) dirtyForms.splice(idx, 1);
        render();
      }

      form.addEventListener('input', check);
      form.addEventListener('change', check);
      form.addEventListener('submit', function () { submittingForm = form; });

      save.addEventListener('click', function () {
        save.disabled = true;
        submitWith(form, saveButton);
        // If validation stopped the submit, let the user try again.
        setTimeout(function () { save.disabled = false; }, 1500);
      });

      discard.addEventListener('click', function () {
        form.reset();
        toArray(form.querySelectorAll('input, select, textarea')).forEach(function (el) {
          try { el.dispatchEvent(new Event('change', { bubbles: true })); } catch (_e) {}
        });
        check();
      });
    });

    if (!window.KitgenixAdminUI.unloadGuard) {
      window.KitgenixAdminUI.unloadGuard = true;
      window.addEventListener('beforeunload', function (e) {
        var pending = dirtyForms.filter(function (f) { return f !== submittingForm && document.body.contains(f); });
        if (!pending.length) return;
        e.preventDefault();
        e.returnValue = '';
        return '';
      });
    }
  }

  /* ─────────────────────────────────────
     DEPENDENT SETTINGS
     - data-kitgenix-depends-on="field-id" on any element: dimmed and inert
       unless that checkbox is ticked (or, for a select/radio group, unless
       its value is in data-kitgenix-depends-value="a,b").
     - data-kitgenix-master-toggle on a checkbox: every setting that follows
       it inside the same card body depends on it.
     Inert fields keep their values and still submit with the form.
  ───────────────────────────────────── */
  function controlActive(control, values) {
    if (!control) return true;
    if (control.type === 'checkbox') return control.checked;
    var val = control.value;
    if (control.type === 'radio') {
      var form = control.form || document;
      var picked = form.querySelector('input[type="radio"][name="' + control.name.replace(/"/g, '\\"') + '"]:checked');
      val = picked ? picked.value : '';
    }
    if (!values.length) return !!val && val !== '0';
    return values.indexOf(val) !== -1;
  }

  function setInactive(el, inactive) {
    el.classList.toggle('kitgenix-is-inactive', inactive);
    if (inactive) {
      el.setAttribute('inert', '');
      el.setAttribute('aria-disabled', 'true');
    } else {
      el.removeAttribute('inert');
      el.removeAttribute('aria-disabled');
    }
  }

  function initDependencies(root) {
    var groups = [];

    toArray(root.querySelectorAll('input[type="checkbox"][data-kitgenix-master-toggle]')).forEach(function (master) {
      var body = master.closest('.kitgenix-card-body');
      if (!body) return;
      var children = toArray(body.children);
      var ownerIndex = -1;
      children.forEach(function (child, i) { if (ownerIndex === -1 && child.contains(master)) ownerIndex = i; });
      if (ownerIndex === -1) return;
      var deps = [];
      var owner = children[ownerIndex];
      toArray(owner.querySelectorAll('.kitgenix-setting-row')).forEach(function (row) {
        if (!row.contains(master)) deps.push(row);
      });
      children.slice(ownerIndex + 1).forEach(function (child) {
        if (child.matches('input[type="hidden"], script, style')) return;
        deps.push(child);
      });
      if (deps.length) groups.push({ control: master, values: [], deps: deps });
    });

    toArray(root.querySelectorAll('[data-kitgenix-depends-on]')).forEach(function (el) {
      var id = el.getAttribute('data-kitgenix-depends-on');
      var control = id ? document.getElementById(id) : null;
      if (!control) return;
      var values = String(el.getAttribute('data-kitgenix-depends-value') || '').split(',').map(function (v) { return v.trim(); }).filter(Boolean);
      groups.push({ control: control, values: values, deps: [el] });
    });

    function refresh() {
      groups.forEach(function (g) {
        var active = controlActive(g.control, g.values);
        g.deps.forEach(function (d) { setInactive(d, !active); });
      });
    }

    if (!groups.length) return;
    root.addEventListener('change', refresh);
    root.addEventListener('reset', function () { setTimeout(refresh, 0); }, true);
    refresh();
  }

  /* ─────────────────────────────────────
     LAZY TABS
     A panel with data-kitgenix-lazy-url is rendered server-side only when it
     is the tab being opened (it runs heavy reports), so switching to it
     loads that URL instead of switching client-side.
  ───────────────────────────────────── */
  function lazyUrlFor(root, tab) {
    var panel = root.querySelector('[data-kitgenix-tab-panel="' + tab + '"][data-kitgenix-lazy-url]');
    return panel ? panel.getAttribute('data-kitgenix-lazy-url') : '';
  }

  function syncWpReferers(root) {
    try {
      var forms = root.querySelectorAll('form[action="options.php"]');
      if (!forms || !forms.length) return;
      var hash = window.location && window.location.hash ? String(window.location.hash) : '';
      toArray(forms).forEach(function (form) {
        var ref = form.querySelector('input[name="_wp_http_referer"]');
        if (!ref) return;
        var base = String(ref.value || '');
        if (!base) {
          base = (window.location && window.location.pathname ? window.location.pathname : '') +
            (window.location && window.location.search ? window.location.search : '');
        }
        base = base.split('#')[0];
        ref.value = base + hash;
      });
    } catch (_e2) {}
  }

  function setUrl(tab) {
    if (!tab) return;
    try {
      var url = new URL(window.location.href);
      url.searchParams.set('tab', tab);
      url.hash = 'kitgenix-tab-' + tab;
      window.history.replaceState({}, '', url.toString());
    } catch (_e) {
      try {
        window.location.hash = 'kitgenix-tab-' + tab;
      } catch (_e2) {}
    }
  }

  function initSearch(root) {
    if (!root) return;
    var searchInput = root.querySelector('.kitgenix-topbar-search-input, .kitgenix-header-search-input');
    var clearBtn = root.querySelector('.kitgenix-search-clear, .kitgenix-header-search-clear');
    if (!searchInput) return;

    function performSearch() {
      var query = (searchInput.value || '').trim().toLowerCase();
      if (clearBtn) {
        clearBtn.style.display = query.length > 0 ? 'inline-block' : 'none';
      }

      var activePanel = root.querySelector('[data-kitgenix-tab-panel]:not([hidden])');
      if (!activePanel) {
        activePanel = root.querySelector('.kitgenix-settings-content') || root;
      }

      var items = toArray(activePanel.querySelectorAll(
        '.form-table tr, .kitgenix-card, .kitgenix-form-group, .kitgenix-setting-row, .kitgenix-section, table.widefat tbody tr, .kitgenix-grid-card, .kitgenix-settings-card'
      ));

      if (!items.length) {
        items = toArray(activePanel.children);
      }

      if (!query) {
        items.forEach(function (item) {
          item.style.display = '';
        });
        var noRes = activePanel.querySelector('.kitgenix-search-no-results');
        if (noRes) noRes.remove();
        return;
      }

      var matchCount = 0;
      items.forEach(function (item) {
        var text = (item.textContent || '').toLowerCase();
        if (text.indexOf(query) !== -1) {
          item.style.display = '';
          matchCount++;
        } else {
          item.style.display = 'none';
        }
      });

      var existingNoRes = activePanel.querySelector('.kitgenix-search-no-results');
      if (matchCount === 0) {
        if (!existingNoRes) {
          var msg = document.createElement('div');
          msg.className = 'kitgenix-search-no-results notice notice-info inline';
          msg.style.margin = '16px 0';
          var msgP = document.createElement('p');
          msgP.textContent = t('noMatches', 'No settings match "%s" in this section.').replace('%s', query);
          msg.appendChild(msgP);
          activePanel.appendChild(msg);
        }
      } else if (existingNoRes) {
        existingNoRes.remove();
      }
    }

    searchInput.addEventListener('input', performSearch);
    searchInput.addEventListener('keyup', function (e) {
      if (e.key === 'Escape') {
        searchInput.value = '';
        performSearch();
        searchInput.blur();
      }
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        searchInput.value = '';
        performSearch();
        searchInput.focus();
      });
    }

    // Global keyboard shortcut: '/' or 'Cmd+K' / 'Ctrl+K' to focus search
    document.addEventListener('keydown', function (e) {
      var tag = (e.target && e.target.tagName ? e.target.tagName.toLowerCase() : '');
      var isInput = tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable);
      if (isInput) return;

      if (e.key === '/' || ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k')) {
        e.preventDefault();
        if (root.KitgenixOpenSearch) {
          root.KitgenixOpenSearch();
        } else {
          searchInput.focus();
        }
        searchInput.select();
      }
    });

    root.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest('.kitgenix-tab-trigger[data-kitgenix-tab]') : null;
      if (a && searchInput.value) {
        setTimeout(performSearch, 50);
      }
    });
  }

  function initMobileMenu(root) {
    var topbar = root.querySelector('.kitgenix-topbar');
    if (!topbar) return;
    var hamburger = topbar.querySelector('.kitgenix-topbar-hamburger');
    var closeBtn = topbar.querySelector('.kitgenix-topbar-close-btn');

    if (hamburger) {
      hamburger.addEventListener('click', function () {
        topbar.classList.toggle('kitgenix-menu-open');
      });
    }

    if (closeBtn) {
      closeBtn.addEventListener('click', function () {
        topbar.classList.remove('kitgenix-menu-open');
      });
    }
  }

  function initDropdowns(root) {
    var topbar = root.querySelector('.kitgenix-topbar');
    if (!topbar) return;

    function closeAll(except) {
      toArray(topbar.querySelectorAll('.kitgenix-menu-item.kitgenix-has-dropdown.kitgenix-dropdown-open')).forEach(function (li) {
        if (li === except) return;
        li.classList.remove('kitgenix-dropdown-open');
        var toggle = li.querySelector('.kitgenix-menu-toggle');
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      });
    }

    topbar.addEventListener('click', function (e) {
      var toggle = e.target && e.target.closest ? e.target.closest('.kitgenix-menu-toggle') : null;
      if (toggle) {
        e.preventDefault();
        var li = toggle.closest('.kitgenix-menu-item');
        if (!li) return;
        var isOpen = li.classList.contains('kitgenix-dropdown-open');
        closeAll(isOpen ? null : li);
        li.classList.toggle('kitgenix-dropdown-open', !isOpen);
        toggle.setAttribute('aria-expanded', String(!isOpen));
        return;
      }
      if (!(e.target && e.target.closest && e.target.closest('.kitgenix-submenu'))) {
        closeAll(null);
      }
    });

    document.addEventListener('click', function (e) {
      if (!topbar.contains(e.target)) closeAll(null);
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeAll(null);
    });
  }

  function initSearchToggle(root) {
    var wrap = root.querySelector('.kitgenix-topbar-search');
    if (!wrap) return;
    var toggle = wrap.querySelector('.kitgenix-search-toggle');
    var input = wrap.querySelector('.kitgenix-topbar-search-input');
    if (!toggle || !input) return;

    function open() {
      wrap.classList.add('kitgenix-search-open');
      toggle.setAttribute('aria-expanded', 'true');
      setTimeout(function () { input.focus(); }, 10);
    }

    function close() {
      if (input.value) return;
      wrap.classList.remove('kitgenix-search-open');
      toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function (e) {
      e.preventDefault();
      if (wrap.classList.contains('kitgenix-search-open')) {
        wrap.classList.remove('kitgenix-search-open');
        toggle.setAttribute('aria-expanded', 'false');
      } else {
        open();
      }
    });

    input.addEventListener('keyup', function (e) {
      if (e.key === 'Escape') {
        input.value = '';
        wrap.classList.remove('kitgenix-search-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
      }
    });

    document.addEventListener('click', function (e) {
      if (!wrap.contains(e.target)) close();
    });

    root.KitgenixOpenSearch = open;
  }

  function initThemeToggle(root) {
    var btn = root.querySelector('.kitgenix-theme-toggle');
    var app = root.classList && root.classList.contains('kitgenix-admin-app') ? root : ( root.closest ? root.closest('.kitgenix-admin-app') : null );
    if (!btn || !app) return;

    var STORAGE_KEY = 'kitgenixAdminTheme';

    function apply(theme) {
      app.setAttribute('data-kitgenix-theme', theme);
      btn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
    }

    var saved = null;
    try { saved = window.localStorage.getItem(STORAGE_KEY); } catch (_e) {}
    var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    apply(saved === 'dark' || saved === 'light' ? saved : (prefersDark ? 'dark' : 'light'));

    btn.addEventListener('click', function () {
      var current = app.getAttribute('data-kitgenix-theme') === 'dark' ? 'dark' : 'light';
      var next = current === 'dark' ? 'light' : 'dark';
      apply(next);
      try { window.localStorage.setItem(STORAGE_KEY, next); } catch (_e) {}
    });
  }

  function initRoot(root) {
    if (!root) return;

    initSearch(root);
    initMobileMenu(root);
    initDropdowns(root);
    initSearchToggle(root);
    initThemeToggle(root);
    initSaveBars(root);
    initDependencies(root);
    var rebuildSectionNav = initSectionNav(root);
    var currentTab = '';

    var searchBox = root.querySelector('.kitgenix-topbar-search-input');
    if (searchBox) {
      var navTimer = null;
      searchBox.addEventListener('input', function () {
        clearTimeout(navTimer);
        navTimer = setTimeout(function () { rebuildSectionNav(currentTab); }, 120);
      });
    }

    var triggers = toArray(root.querySelectorAll('.kitgenix-tab-trigger[data-kitgenix-tab]'));
    var panels = toArray(root.querySelectorAll('[data-kitgenix-tab-panel]'));
    var conditionalItems = toArray(root.querySelectorAll('[data-kitgenix-tab-hide-on], [data-kitgenix-tab-show-on]'));
    if (!triggers.length || !panels.length) {
      // Single-panel pages (no tabs) still get the section nav.
      rebuildSectionNav(root.getAttribute('data-kitgenix-default-tab') || '');
      return;
    }

    function parseTabList(value) {
      return String(value || '')
        .split(',')
        .map(function (item) { return String(item || '').trim(); })
        .filter(Boolean);
    }

    function defaultTab() {
      return root.getAttribute('data-kitgenix-default-tab') || (triggers[0] ? triggers[0].getAttribute('data-kitgenix-tab') : '') || '';
    }

    function setActive(tab) {
      tab = resolveTabAlias(root, tab);
      if (!tab) tab = defaultTab();
      currentTab = tab;

      // Collect the parent <li> of any active trigger first, then apply once at the
      // end. A dropdown's <li> can wrap several triggers (see .kitgenix-has-dropdown),
      // so toggling li active state trigger-by-trigger would let a later, inactive
      // sibling clobber an earlier, active one.
      var activeLis = [];

      triggers.forEach(function (a) {
        var t = a.getAttribute('data-kitgenix-tab') || '';
        var active = t === tab;
        a.classList.toggle('nav-tab-active', active);
        a.classList.toggle('kitgenix-active', active);
        if (active) a.setAttribute('aria-current', 'page');
        else a.removeAttribute('aria-current');
        if (active) {
          var li = a.closest('.kitgenix-menu-item');
          if (li && activeLis.indexOf(li) === -1) activeLis.push(li);
        }
      });

      toArray(root.querySelectorAll('.kitgenix-topbar-menu .kitgenix-menu-item')).forEach(function (li) {
        li.classList.toggle('kitgenix-active', activeLis.indexOf(li) !== -1);
      });

      panels.forEach(function (p) {
        var t = p.getAttribute('data-kitgenix-tab-panel') || '';
        var show = t === tab;
        if (show) {
          p.removeAttribute('hidden');
          p.style.display = '';
          p.setAttribute('aria-hidden', 'false');
        } else {
          p.setAttribute('hidden', 'hidden');
          p.style.display = 'none';
          p.setAttribute('aria-hidden', 'true');
        }
      });

      conditionalItems.forEach(function (item) {
        var hideOn = parseTabList(item.getAttribute('data-kitgenix-tab-hide-on'));
        var showOn = parseTabList(item.getAttribute('data-kitgenix-tab-show-on'));
        var show = true;

        if (showOn.length) {
          show = showOn.indexOf(tab) !== -1;
        }
        if (hideOn.length && hideOn.indexOf(tab) !== -1) {
          show = false;
        }

        if (show) {
          item.removeAttribute('hidden');
          item.style.display = '';
          item.setAttribute('aria-hidden', 'false');
        } else {
          item.setAttribute('hidden', 'hidden');
          item.style.display = 'none';
          item.setAttribute('aria-hidden', 'true');
        }
      });

      syncWpReferers(root);
      rebuildSectionNav(tab);
    }

    root.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest('.kitgenix-tab-trigger[data-kitgenix-tab]') : null;
      if (!a) return;
      var tab = a.getAttribute('data-kitgenix-tab') || '';
      if (!tab) return;
      e.preventDefault();
      var lazy = lazyUrlFor(root, tab);
      if (lazy) {
        window.location.href = lazy;
        return;
      }
      setActive(tab);
      setUrl(tab);

      var topbar = root.querySelector('.kitgenix-topbar');
      if (topbar) {
        topbar.classList.remove('kitgenix-menu-open');
      }
    });

    window.addEventListener('hashchange', function () {
      setActive(getHashTab() || getQueryTab() || defaultTab());
    });

    root.addEventListener('submit', function () {
      syncWpReferers(root);
    }, true);

    setActive(getHashTab() || getQueryTab() || defaultTab());
  }

  /* ─────────────────────────────────────
     ADMIN NOTICES
     WordPress moves admin notices (from WordPress itself and other plugins)
     to just after the page's .wp-header-end, or failing that its first
     heading. On Kitgenix screens that first heading is a card title, so
     notices landed inside the first card. Each screen gets a notices area
     right below the header, marked as the header end so WordPress puts
     notices there; any that still land in the header or straight after a
     heading are moved into it. Notices marked .inline stay where they are.
  ───────────────────────────────────── */
  var NOTICE_SELECTOR = 'div.notice, div.error, div.updated, div.settings-error';
  var HEADER_SELECTOR = '.kitgenix-topbar, .kitgenix-hub-header, .kitgenix-header-bar, .kitgenix-settings-header, .kitgenix-analytics-header';

  function noticesArea(app) {
    var area = app.querySelector('.kitgenix-admin-notices');
    if (area) return area;
    var header = app.querySelector(HEADER_SELECTOR);
    area = document.createElement('div');
    area.className = 'kitgenix-admin-notices';
    if (!document.querySelector('.wp-header-end')) {
      var end = document.createElement('hr');
      end.className = 'wp-header-end';
      area.appendChild(end);
    }
    if (header && header.parentNode) {
      header.parentNode.insertBefore(area, header.nextSibling);
    } else {
      app.insertBefore(area, app.firstChild);
    }
    return area;
  }

  function isAdminNotice(n) {
    return n && n.nodeType === 1 && n.matches && n.matches(NOTICE_SELECTOR) &&
      !n.matches('.inline, .below-h2') && !n.closest('.kitgenix-modal, .kitgenix-admin-notices');
  }

  // Where WordPress (or the old Kitgenix code) would have put a notice.
  function isMisplaced(n, app) {
    if (n.closest(HEADER_SELECTOR)) return true;
    var prev = n.previousElementSibling;
    while (prev && prev.matches(NOTICE_SELECTOR)) prev = prev.previousElementSibling;
    if (prev && /^H[12]$/.test(prev.tagName)) return true;
    // Just above the app wrapper, where admin_notices prints them.
    var wrap = app.closest('.wrap') || app;
    return n.parentNode === wrap.parentNode && !!(n.compareDocumentPosition(wrap) & Node.DOCUMENT_POSITION_FOLLOWING);
  }

  function normalizeNotices() {
    try {
      toArray(document.querySelectorAll('.kitgenix-admin-app')).forEach(function (app) {
        var area = noticesArea(app);
        var wrap = app.closest('.wrap') || app;
        var scope = wrap.parentNode || app;
        toArray(scope.querySelectorAll(NOTICE_SELECTOR)).forEach(function (n) {
          if (!isAdminNotice(n)) return;
          if (!app.contains(n) && n.parentNode !== wrap.parentNode) return;
          if (!isMisplaced(n, app)) return;
          area.appendChild(n);
        });
      });
    } catch (_e) {}
  }

  function armNoticeObserver() {
    try {
      if (!window.MutationObserver) return;
      var queued = false;
      var mo = new MutationObserver(function (mutations) {
        var hit = false;
        for (var i = 0; i < mutations.length && !hit; i++) {
          var added = mutations[i].addedNodes || [];
          for (var j = 0; j < added.length; j++) {
            var node = added[j];
            if (!node || node.nodeType !== 1) continue;
            if ((node.matches && node.matches(NOTICE_SELECTOR)) || (node.querySelector && node.querySelector(NOTICE_SELECTOR))) { hit = true; break; }
          }
        }
        if (hit && !queued) {
          queued = true;
          setTimeout(function () { queued = false; normalizeNotices(); }, 0);
        }
      });
      mo.observe(document.body, { childList: true, subtree: true });
    } catch (_e) {}
  }

  // Measures the sticky topbar's real rendered height (it can wrap to two
  // lines on narrower desktop widths) and exposes it as --kitgenix-sticky-offset
  // so the settings sidebar (see kitgenix-admin-ui.css) can stick flush beneath
  // it instead of relying on a guessed pixel offset.
  function initStickyOffset(root) {
    if (!root) return;
    var topbar = root.querySelector('.kitgenix-topbar');
    if (!topbar) return;

    function sync() {
      try {
        var top = parseFloat(getComputedStyle(topbar).top) || 0;
        var offset = Math.ceil(top + topbar.getBoundingClientRect().height + 16);
        root.style.setProperty('--kitgenix-sticky-offset', offset + 'px');
      } catch (_e) {}
    }

    sync();

    if (window.ResizeObserver) {
      try {
        new ResizeObserver(sync).observe(topbar);
      } catch (_e) {}
    }

    var resizeTimer = null;
    window.addEventListener('resize', function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(sync, 100);
    });
    window.addEventListener('load', sync);
  }

  function boot() {
    normalizeNotices();
    // When a tab's own collapsibles open or close, section positions move.
    document.addEventListener('click', function (e) {
      if (e.target && e.target.closest && e.target.closest('.kitgenix-collapsible-trigger')) {
        setTimeout(function () { window.dispatchEvent(new Event('scroll')); }, 50);
      }
    });
    armNoticeObserver();
    window.addEventListener('load', normalizeNotices);
    var apps = toArray(document.querySelectorAll('.kitgenix-admin-app, [data-kitgenix-tabs]'));
    apps.forEach(initRoot);
    apps.forEach(initStickyOffset);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
