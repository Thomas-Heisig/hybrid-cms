(() => {
  const root = document.documentElement;
  const bulkForm = document.querySelector('[data-media-bulk]');
  if (bulkForm) {
    const selectedInputs = Array.from(document.querySelectorAll('[data-media-select]'));
    const count = bulkForm.querySelector('[data-media-selected-count]');
    const submit = bulkForm.querySelector('[data-media-bulk-submit]');
    const clear = bulkForm.querySelector('[data-media-bulk-clear]');
    const selectAll = bulkForm.querySelector('[data-media-bulk-all]');
    const action = bulkForm.querySelector('[name="bulk_action"]');
    const confirm = bulkForm.querySelector('[name="confirm"]');
    const updateBulk = () => {
      const total = selectedInputs.filter((input) => input.checked).length;
      if (count) count.textContent = String(total);
      if (submit) submit.disabled = total === 0 || !action?.value || !confirm?.checked;
      if (selectAll) {
        selectAll.checked = selectedInputs.length > 0 && total === selectedInputs.length;
        selectAll.indeterminate = total > 0 && total < selectedInputs.length;
      }
    };
    selectedInputs.forEach((input) => input.addEventListener('change', updateBulk));
    action?.addEventListener('change', updateBulk);
    confirm?.addEventListener('change', updateBulk);
    clear?.addEventListener('click', () => {
      selectedInputs.forEach((input) => { input.checked = false; });
      if (action) action.value = '';
      if (confirm) confirm.checked = false;
      updateBulk();
    });
    selectAll?.addEventListener('change', () => {
      selectedInputs.forEach((input) => { input.checked = selectAll.checked; });
      updateBulk();
    });
    updateBulk();
  }
  document.querySelectorAll('[data-calendar-display] input[type="checkbox"]').forEach((control) => {
    control.addEventListener('change', () => {
      const form = control.closest('form');
      if (form) form.requestSubmit();
    });
  });
  const themeSearch = document.querySelector('#theme-catalog-search');
  if (themeSearch) {
    const cards = Array.from(document.querySelectorAll('[data-theme-card-search]'));
    themeSearch.addEventListener('input', () => {
      const needle = themeSearch.value.trim().toLocaleLowerCase();
      cards.forEach((card) => {
        card.hidden = needle !== '' && !card.dataset.themeCardSearch.includes(needle);
      });
    });
  }
  const contactSearch = document.querySelector('#contact-search');
  if (contactSearch) {
    const cards = Array.from(document.querySelectorAll('[data-contact-search]'));
    const applySearch = () => {
      const needle = contactSearch.value.trim().toLocaleLowerCase();
      cards.forEach((card) => {
        card.hidden = needle !== '' && !card.dataset.contactSearch.includes(needle);
      });
    };
    contactSearch.addEventListener('input', applySearch);
  }
  document.querySelectorAll('[data-confirm]').forEach((control) => {
    const form = control.closest('form');
    if (!form) return;
    form.addEventListener('submit', (event) => {
      if (!confirm(control.dataset.confirm || 'Aktion wirklich durchführen?')) {
        event.preventDefault();
      }
    });
  });
  const themeButton = document.querySelector('.cms-theme-toggle');
  let canStore = true;
  let savedTheme = null;
  try {
    savedTheme = localStorage.getItem('hybrid-cms-admin-theme');
  } catch {
    canStore = false;
  }
  if (savedTheme === 'light' || savedTheme === 'dark') {
    root.dataset.theme = savedTheme;
  }
  if (themeButton) {
    const updateThemeButton = () => {
      const current = root.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
      themeButton.textContent = current === 'dark' ? 'Heller Modus' : 'Dunkler Modus';
      themeButton.title = canStore ? 'Darstellung umschalten' : 'Darstellung nur für diese Seite ändern';
    };
    updateThemeButton();
    themeButton.hidden = false;
    themeButton.addEventListener('click', () => {
      const current = root.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
      root.dataset.theme = current === 'dark' ? 'light' : 'dark';
      try {
        localStorage.setItem('hybrid-cms-admin-theme', root.dataset.theme);
      } catch {
        canStore = false;
      }
      updateThemeButton();
    });
  }

  const sidebarButton = document.querySelector('.cms-sidebar-toggle');
  if (sidebarButton) {
    let canStoreSidebar = true;
    try {
      document.body.classList.toggle('cms-nav-collapsed', localStorage.getItem('hybrid-cms-admin-sidebar') === 'collapsed');
    } catch {
      canStoreSidebar = false;
    }
    const syncSidebar = () => {
      const collapsed = document.body.classList.contains('cms-nav-collapsed');
      sidebarButton.setAttribute('aria-pressed', String(collapsed));
      sidebarButton.setAttribute('aria-label', collapsed ? 'Seitenleiste ausklappen' : 'Seitenleiste einklappen');
      sidebarButton.title = canStoreSidebar ? '' : 'Einstellung gilt nur für diese Seite';
    };
    sidebarButton.hidden = false;
    syncSidebar();
    sidebarButton.addEventListener('click', () => {
      const collapsed = document.body.classList.toggle('cms-nav-collapsed');
      try {
        localStorage.setItem('hybrid-cms-admin-sidebar', collapsed ? 'collapsed' : 'expanded');
      } catch {
        canStoreSidebar = false;
      }
      syncSidebar();
    });
  }

  document.querySelectorAll('.cms-mobile-menu, .cms-user-menu').forEach((menu) => {
    menu.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && menu.open) {
        menu.open = false;
        menu.querySelector('summary').focus();
      }
    });
  });

  let tabId = 0;
  const tabGroups = [];
  document.querySelectorAll('[data-cms-tabs]').forEach((group) => {
    const panels = Array.from(group.children).filter((child) => child.hasAttribute('data-cms-tab'));
    if (panels.length < 2) return;
    const list = document.createElement('div');
    list.className = 'cms-tabs';
    list.setAttribute('role', 'tablist');
    list.setAttribute('aria-label', group.dataset.cmsTabs || 'Bereiche');
    const buttons = panels.map((panel) => {
      const id = `cms-tab-${++tabId}`;
      const button = document.createElement('button');
      button.type = 'button';
      button.id = id;
      button.textContent = panel.dataset.cmsTab;
      button.dataset.short = panel.dataset.cmsTab.slice(0, 1);
      button.setAttribute('role', 'tab');
      if (!panel.id) panel.id = `${id}-panel`;
      button.setAttribute('aria-controls', panel.id);
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', id);
      list.append(button);
      return button;
    });
    const select = (index, focus = false) => {
      panels.forEach((panel, i) => {
        panel.hidden = i !== index;
        if (i === index && panel.tagName === 'DETAILS') panel.open = true;
        buttons[i].setAttribute('aria-selected', String(i === index));
        buttons[i].tabIndex = i === index ? 0 : -1;
      });
      if (focus) buttons[index].focus();
    };
    buttons.forEach((button, index) => {
      button.addEventListener('click', () => select(index));
      button.addEventListener('keydown', (event) => {
        const key = event.key;
        let next = index;
        if (key === 'ArrowRight') next = (index + 1) % buttons.length;
        else if (key === 'ArrowLeft') next = (index + buttons.length - 1) % buttons.length;
        else if (key === 'Home') next = 0;
        else if (key === 'End') next = buttons.length - 1;
        else return;
        event.preventDefault();
        select(next, true);
      });
    });
    group.insertBefore(list, panels[0]);
    tabGroups.push({ group, panels, select });
    const preferred = panels.findIndex((panel) => panel.hasAttribute('data-cms-tab-active'));
    select(preferred < 0 ? 0 : preferred);
  });

  const showTarget = (target) => {
    if (!target) return;
    tabGroups.forEach(({ group, panels, select }) => {
      let index = panels.findIndex((panel) => panel === target || panel.contains(target));
      if (index < 0 && location.hash && group.dataset.cmsTabs === 'Navigationsbereiche') {
        index = panels.findIndex((panel) => Array.from(panel.querySelectorAll('a[href]')).some((link) =>
          link.pathname === location.pathname && link.hash === location.hash));
      }
      if (index >= 0) select(index);
    });
  };
  const openFragment = () => {
    const target = document.getElementById(location.hash.slice(1));
    showTarget(target);
    if (target && target.tagName === 'DETAILS') target.open = true;
  };
  window.addEventListener('hashchange', openFragment);
  openFragment();

  const websiteForm = document.querySelector('form[data-website-form]');
  if (websiteForm && websiteForm instanceof HTMLFormElement) {
    const status = websiteForm.querySelector('[data-website-action-status]');
    const markDirty = () => {
      if (status instanceof HTMLElement) {
        status.textContent = 'Ungespeicherte Änderungen — bitte vor dem Verlassen speichern.';
      }
    };
    const renumberFieldset = (fieldset) => {
      const rows = Array.from(fieldset.querySelectorAll('[data-website-row]'));
      rows.forEach((row, index) => {
        row.querySelector('.website-row-number')?.replaceChildren(String(index + 1));
        row.querySelectorAll('input, select').forEach((control) => {
          if (!(control instanceof HTMLInputElement || control instanceof HTMLSelectElement)) return;
          control.name = control.name.replace(/\[[0-9]+\]/, `[${index}]`);
        });
        row.querySelectorAll('label').forEach((label) => {
          const suffix = label.htmlFor.split('-').at(-1);
          const name = { label: 'Beschriftung', target: 'Ziel', media: 'Kartenbild' }[suffix];
          if (name) label.textContent = `${name} ${index + 1}`;
        });
        row.querySelector('[data-website-move="up"]')?.setAttribute('aria-label', `Eintrag ${index + 1} nach oben`);
        row.querySelector('[data-website-move="down"]')?.setAttribute('aria-label', `Eintrag ${index + 1} nach unten`);
        row.querySelector('[data-website-clear]')?.setAttribute('aria-label', `Eintrag ${index + 1} leeren`);
      });
    };

    websiteForm.querySelectorAll('[data-website-row]').forEach((row) => {
      const fieldset = row.closest('.website-link-fieldset');
      row.querySelectorAll('[data-website-move], [data-website-clear]').forEach((button) => { button.hidden = false; });
      row.querySelector('[data-website-move="up"]')?.addEventListener('click', () => {
        const previous = row.previousElementSibling;
        if (previous && previous.hasAttribute('data-website-row')) {
          row.parentElement?.insertBefore(row, previous);
          if (fieldset instanceof HTMLElement) renumberFieldset(fieldset);
          row.parentElement?.dispatchEvent(new CustomEvent('cms-list-reordered', { detail: row }));
          markDirty();
        }
      });
      row.querySelector('[data-website-move="down"]')?.addEventListener('click', () => {
        const next = row.nextElementSibling;
        if (next && next.hasAttribute('data-website-row')) {
          row.parentElement?.insertBefore(next, row);
          if (fieldset instanceof HTMLElement) renumberFieldset(fieldset);
          row.parentElement?.dispatchEvent(new CustomEvent('cms-list-reordered', { detail: row }));
          markDirty();
        }
      });
      row.querySelector('[data-website-clear]')?.addEventListener('click', () => {
        row.querySelectorAll('input, select').forEach((control) => {
          if (control instanceof HTMLInputElement) control.value = '';
          if (control instanceof HTMLSelectElement) control.value = '';
        });
        markDirty();
      });
    });

    websiteForm.querySelectorAll('[data-character-limit]').forEach((input) => {
      if (!(input instanceof HTMLInputElement)) return;
      const limit = Number(input.dataset.characterLimit);
      const count = document.createElement('small');
      count.className = 'website-character-count';
      const update = () => {
        count.textContent = `${input.value.length}/${limit}`;
        count.dataset.over = input.value.length > limit ? '1' : '0';
      };
      input.insertAdjacentElement('afterend', count);
      input.addEventListener('input', () => { update(); markDirty(); });
      update();
    });
    websiteForm.addEventListener('change', markDirty);
    websiteForm.addEventListener('input', markDirty);
  }

  // Navigation retains exactly the existing form rows and submitted array indexes.
  // Tree links reveal a real editor row; merely displaying the tree never reorders or
  // reparents a row, changes a field, or excludes a hidden field from form submission.
  function websiteNavigationView(container) {
    const controls = document.createElement('div');
    controls.className = 'cms-list-controls website-navigation-controls';
    const makeSelect = (label, options) => {
      const field = document.createElement('label');
      field.append(label, ' ');
      const select = document.createElement('select');
      for (const [value, caption] of options) {
        const option = document.createElement('option');
        option.value = value; option.textContent = caption; select.append(option);
      }
      field.append(select); controls.append(field);
      return select;
    };
    const mode = makeSelect('Ansicht', [['list', 'Liste'], ['tree', 'Baum']]);
    const size = makeSelect('Einträge pro Seite', [['5','5'],['10','10'],['20','20'],['40','40'],['all','Alle']]);
    const search = document.createElement('input');
    search.type = 'search'; search.placeholder = 'Navigation durchsuchen';
    search.setAttribute('aria-label','Navigation durchsuchen'); controls.append(search);
    const previous = document.createElement('button'); previous.type = 'button'; previous.textContent = 'Zurück';
    const next = document.createElement('button'); next.type = 'button'; next.textContent = 'Weiter';
    const add = document.createElement('button'); add.type = 'button'; add.textContent = 'Neuen Eintrag bearbeiten';
    const status = document.createElement('span'); status.setAttribute('aria-live','polite');
    controls.append(previous, status, next, add);
    container.before(controls);
    const tree = document.createElement('div');
    tree.className = 'website-navigation-tree'; tree.setAttribute('aria-label','Menühierarchie');
    container.before(tree);
    let page = 0, selected = null;
    const rows = () => Array.from(container.children);
    const input = (row, field) => row.querySelector('[name$="[' + field + ']"]');
    const info = (row) => {
      const label = input(row,'label'), target = input(row,'target'), parent = input(row,'parent');
      return {row,label:label.value.trim(),target:target.value,parent:parent.value,
        caption:target.selectedOptions[0]?.textContent ?? '',
        parentCaption:parent.selectedOptions[0]?.textContent ?? ''};
    };
    const nonempty = (entry) => Boolean(entry.label || entry.target || entry.parent);
    const match = (entry, term) => [entry.label,entry.target,entry.caption,entry.parent,entry.parentCaption]
      .join(' ').toLocaleLowerCase('de').includes(term);
    const render = (reveal = null) => {
      const entries = rows().map(info);
      const term = search.value.trim().toLocaleLowerCase('de');
      const limit = size.value === 'all' ? 100 : Number(size.value);
      let visible = [];
      tree.replaceChildren();
      tree.hidden = mode.value !== 'tree';
      if (mode.value === 'tree') {
        // Only a unique top-level target can be a parent. Invalid/ambiguous references
        // stay visible as individual entries for correction, never silently reparented.
        const roots = entries.filter(entry => nonempty(entry) && !entry.parent);
        const groups = roots.map(root => ({root, children:[]}));
        const orphans = [];
        for (const child of entries.filter(entry => nonempty(entry) && entry.parent)) {
          const parents = groups.filter(group => group.root.target && group.root.target === child.parent);
          if (parents.length === 1 && child.target !== child.parent) parents[0].children.push(child);
          else orphans.push({root:child,children:[],orphan:true});
        }
        let matches = [...groups,...orphans].filter(group =>
          group.root.row === reveal || group.children.some(child=>child.row===reveal) ||
          match(group.root,term) || group.children.some(child=>match(child,term)));
        // Tree pagination counts root groups; a parent and its children remain together.
        if (reveal) {
          const groupIndex = matches.findIndex(group => group.root.row===reveal || group.children.some(child=>child.row===reveal));
          if (groupIndex >= 0) page = Math.floor(groupIndex / limit);
        }
        const pages = Math.max(1,Math.ceil(matches.length/limit)); page = Math.max(0,Math.min(page,pages-1));
        const pageGroups = matches.slice(page*limit,(page+1)*limit);
        const members = pageGroups.flatMap(group => [group.root,...group.children]);
        if (reveal) selected = reveal;
        else if (!members.some(entry => entry.row === selected)) selected = members[0]?.row ?? null;
        visible = selected ? [selected] : [];
        const list = document.createElement('ul');
        const treeEntry = (entry, orphan=false) => {
          const li = document.createElement('li');
          const button = document.createElement('button');
          button.type = 'button';
          button.textContent = (entry.label || entry.caption || 'Unbeschrifteter Eintrag')+
            (orphan ? ' · Übergeordnetes Ziel prüfen' : '');
          button.setAttribute('aria-pressed',String(entry.row === selected));
          button.addEventListener('click',()=> {selected=entry.row;render();input(entry.row,'label')?.focus();});
          li.append(button); return li;
        };
        for (const group of pageGroups) {
          const li = treeEntry(group.root, group.orphan);
          if (group.children.length) {
            const children = document.createElement('ul');
            for (const child of group.children) children.append(treeEntry(child));
            li.append(children);
          }
          list.append(li);
        }
        if (pageGroups.length) tree.append(list);
        else tree.textContent = 'Keine passenden Menüeinträge. Einen neuen Eintrag kannst du unten bearbeiten.';
        status.textContent = matches.length+' Menügruppen · '+members.length+' Einträge auf dieser Seite · Seite '+(page+1)+' von '+pages;
        previous.disabled = page===0; next.disabled=page+1>=pages;
      } else {
        const matches = entries.filter(entry => !term || match(entry,term));
        if (reveal) {
          const index = matches.findIndex(entry=>entry.row===reveal);
          if(index>=0)page=Math.floor(index/limit);
        }
        const pages=Math.max(1,Math.ceil(matches.length/limit));page=Math.max(0,Math.min(page,pages-1));
        visible=matches.slice(page*limit,(page+1)*limit).map(entry=>entry.row);
        status.textContent=entries.filter(nonempty).length+' belegte Einträge · '+matches.length+' Plätze · Seite '+(page+1)+' von '+pages;
        previous.disabled=page===0;next.disabled=page+1>=pages;
      }
      const set = new Set(visible);
      for(const row of rows()) row.hidden=!set.has(row);
      add.disabled = !entries.some(entry=>!nonempty(entry));
    };
    const refresh = () => {page=0; selected=null; render();};
    for (const control of [mode,size,search]) {
      control.addEventListener('input',event=>event.stopPropagation());
      control.addEventListener('change',event=>event.stopPropagation());
    }
    search.addEventListener('input',refresh);
    search.addEventListener('keydown',event=>{if(event.key==='Enter')event.preventDefault();});
    mode.addEventListener('change',refresh); size.addEventListener('change',()=>{page=0;render(selected);});
    previous.addEventListener('click',()=>{page--;selected=null;render();});
    next.addEventListener('click',()=>{page++;selected=null;render();});
    add.addEventListener('click',()=>{
      const empty=rows().map(info).find(entry=>!nonempty(entry));
      if(!empty)return;
      search.value='';selected=empty.row;render(empty.row);input(empty.row,'label')?.focus();
    });
    container.addEventListener('change',event=>{
      if(mode.value==='tree')render(event.target.closest('[data-website-row]'));
    });
    container.addEventListener('click',event=>{
      if(event.target.closest('[data-website-clear]'))render(event.target.closest('[data-website-row]'));
    });
    container.addEventListener('cms-list-reordered',event=>{search.value='';render(event.detail);});
    render();
    return {reveal(target) {const row=target.closest('[data-website-row]');if(!row||!container.contains(row))return;search.value='';render(row);}};
  }
  const listGroups = [];
  document.querySelectorAll('[data-cms-paginate], .cms-main ul.content-list').forEach((container) => {
    // Server already selected the page; never hide a second subset in the browser.
    if (container.dataset.cmsServerPaginated !== undefined) return;
    if (container.hasAttribute('data-website-navigation')) { listGroups.push(websiteNavigationView(container)); return; }
    let items = Array.from(container.children);
    const configuredSize = Number(container.dataset.cmsPageSize);
    const pageSize = Number.isInteger(configuredSize) && configuredSize > 0 ? configuredSize
      : items.some((item) =>
        item.querySelectorAll('input:not([type="hidden"]), textarea, select').length >= 3) ? 2 : 5;
    if (items.length <= pageSize) return;
    const controls = document.createElement('div');
    controls.className = 'cms-list-controls';
    const search = document.createElement('input');
    search.type = 'search';
    search.placeholder = 'Auf dieser Seite suchen';
    search.setAttribute('aria-label', 'Einträge auf dieser Seite suchen');
    const previous = document.createElement('button');
    previous.type = 'button';
    previous.textContent = 'Zurück';
    const next = document.createElement('button');
    next.type = 'button';
    next.textContent = 'Weiter';
    const status = document.createElement('span');
    status.setAttribute('aria-live', 'polite');
    controls.append(search, previous, status, next);
    container.before(controls);
    const labels = new Map(items.map((item) => {
      const copy = item.cloneNode(true);
      copy.querySelectorAll('input, textarea, select').forEach((field) => field.remove());
      return [item, copy.textContent];
    }));
    let page = 0;
    const render = () => {
      const term = search.value.trim().toLocaleLowerCase('de');
      const matches = items.filter((item) => {
        const values = Array.from(item.querySelectorAll('input:not([type="hidden"]):not([type="password"]), textarea, select'))
          .map((field) => field.tagName === 'SELECT'
            ? Array.from(field.selectedOptions, (option) => `${option.value} ${option.textContent}`).join(' ')
            : field.value).join(' ');
        return `${labels.get(item)} ${values}`.toLocaleLowerCase('de').includes(term);
      });
      const pages = Math.max(1, Math.ceil(matches.length / pageSize));
      page = Math.min(page, pages - 1);
      const visible = new Set(matches.slice(page * pageSize, (page + 1) * pageSize));
      items.forEach((item) => { item.hidden = !visible.has(item); });
      previous.disabled = page === 0;
      next.disabled = page + 1 >= pages;
      status.textContent = `${matches.length} Einträge · Seite ${page + 1} von ${pages}`;
    };
    search.addEventListener('input', () => { page = 0; render(); });
    search.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') event.preventDefault();
    });
    previous.addEventListener('click', () => { page--; render(); });
    next.addEventListener('click', () => { page++; render(); });
    container.addEventListener('cms-list-reordered', (event) => {
      items = Array.from(container.children);
      search.value = '';
      page = Math.max(0, Math.floor(items.indexOf(event.detail) / pageSize));
      render();
    });
    listGroups.push({ reveal(target) {
      const index = items.findIndex((item) => item.contains(target));
      if (index >= 0) {
        search.value = '';
        page = Math.floor(index / pageSize);
        render();
      }
    } });
    render();
  });
  let invalidPending = false;
  document.addEventListener('invalid', (event) => {
    if (invalidPending) return;
    invalidPending = true;
    queueMicrotask(() => { invalidPending = false; });
    showTarget(event.target);
    listGroups.forEach((group) => group.reveal(event.target));
  }, true);

  const upload = document.querySelector('[data-media-upload]');
  if (upload && typeof XMLHttpRequest !== 'undefined' && typeof FormData !== 'undefined'
      && typeof FormData.prototype.set === 'function') {
    // The form contains a hidden input named action, which shadows HTMLFormElement.action.
    const endpoint = upload.getAttribute('action');
    const progress = upload.querySelector('progress');
    const status = upload.querySelector('[data-upload-status]');
    const button = upload.querySelector('button[type="submit"]');
    const input = upload.querySelector('input[type="file"]');
    const label = upload.querySelector('[data-upload-label]');
    let uploading = false;
    input.multiple = true;
    label.textContent = 'Dateien hochladen (JPEG, PNG, GIF, WebP, MP3, MP4 oder PDF; höchstens 20 MiB je Datei)';
    upload.addEventListener('submit', (event) => {
      event.preventDefault();
      if (uploading) return;
      const files = Array.from(input.files);
      if (files.length === 0) return;
      const total = files.reduce((sum, file) => sum + file.size, 0);
      let completed = 0;
      let bytesCompleted = 0;
      uploading = true;
      button.disabled = true;
      input.disabled = true;
      progress.hidden = false;
      progress.value = 0;
      const fail = (reason) => {
        uploading = false;
        button.disabled = false;
        input.disabled = false;
        input.value = '';
        status.textContent = `${reason} ${completed} von ${files.length} Dateien bestätigt. `
          + 'Bitte den Medienkatalog vor einem erneuten Versuch prüfen und die verbleibenden Dateien neu auswählen.';
      };
      const sendNext = () => {
        const file = files[completed];
        const data = new FormData(upload);
        data.set('image', file, file.name);
        const request = new XMLHttpRequest();
        status.textContent = `Datei ${completed + 1} von ${files.length} wird übertragen …`;
        request.open('POST', endpoint);
        request.setRequestHeader('X-CMS-Upload-Progress', '1');
        request.upload.addEventListener('progress', (update) => {
          if (update.lengthComputable && update.total > 0) {
            const fraction = Math.min(1, update.loaded / update.total);
            progress.value = Math.min(100, Math.round(total > 0
              ? (bytesCompleted + file.size * fraction) * 100 / total
              : (completed + fraction) * 100 / files.length));
          }
        });
        request.upload.addEventListener('load', () => {
          status.textContent = `Datei ${completed + 1} von ${files.length} wird geprüft und gespeichert …`;
        });
        request.addEventListener('load', () => {
          if (request.status !== 204) {
            fail(`Upload nicht bestätigt (HTTP ${request.status}).`);
            return;
          }
          completed++;
          bytesCompleted += file.size;
          if (completed < files.length) {
            sendNext();
          } else {
            uploading = false;
            status.textContent = 'Alle Dateien gespeichert. Der Medienkatalog wird aktualisiert …';
            const uploadedId = request.getResponseHeader?.('X-CMS-Upload-Media-Id') ?? '';
            window.location.assign(files.length === 1 && /^[a-f0-9]{32}$/.test(uploadedId)
              ? endpoint + '?selected=' + uploadedId + '&tab=edit' : endpoint);
          }
        });
        request.addEventListener('error', () => fail('Verbindung unterbrochen.'));
        request.send(data);
      };
      sendNext();
    });
    window.addEventListener('beforeunload', (event) => {
      if (uploading) event.preventDefault();
    });
  }

  const mediaSelect = document.querySelector('#edit-media');
  const mediaDialog = document.querySelector('[data-media-picker]');
  const mediaOpen = document.querySelector('[data-media-picker-open]');
  if (mediaSelect && mediaDialog && mediaOpen && typeof mediaDialog.showModal === 'function') {
    const search = mediaDialog.querySelector('[data-media-picker-search]');
    const list = mediaDialog.querySelector('[data-media-picker-list]');
    const count = mediaDialog.querySelector('[data-media-picker-count]');
    let rows = [];
    const filter = () => {
      const term = search.value.trim().toLocaleLowerCase('de');
      let visible = 0;
      rows.forEach(({ label, text }) => {
        label.hidden = !text.toLocaleLowerCase('de').includes(term);
        if (!label.hidden) visible++;
      });
      count.textContent = `${visible} von ${rows.length} Medien angezeigt`;
    };
    mediaOpen.hidden = false;
    mediaOpen.addEventListener('click', () => {
      list.replaceChildren();
      search.value = '';
      rows = Array.from(mediaSelect.options, (option) => {
        const label = document.createElement('label');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.checked = option.selected;
        const text = option.textContent;
        label.append(checkbox);
        if (option.dataset?.thumb) {
          const image = document.createElement('img');
          image.src = option.dataset.thumb;
          image.alt = '';
          image.loading = 'lazy';
          image.decoding = 'async';
          image.className = 'cms-media-picker-thumb';
          label.append(image);
        }
        label.append(document.createTextNode(text));
        list.append(label);
        return { label, checkbox, option, text };
      });
      filter();
      mediaDialog.showModal();
      search.focus();
    });
    search.addEventListener('input', filter);
    search.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') event.preventDefault();
    });
    mediaDialog.querySelector('[data-media-picker-apply]').addEventListener('click', () => {
      let changed = false;
      rows.forEach(({ checkbox, option }) => {
        if (option.selected !== checkbox.checked) changed = true;
        option.selected = checkbox.checked;
      });
      if (changed) mediaSelect.dispatchEvent(new Event('change', { bubbles: true }));
      mediaDialog.close();
    });
    mediaDialog.querySelector('[data-media-picker-cancel]').addEventListener('click', () => mediaDialog.close());
  }

  const editor = document.querySelector('[data-editor-form]');
  if (editor) {
    let dirty = editor.dataset.editorDirty === 'true';
    const indicator = document.querySelector('[data-editor-state]');
    const setDirty = (event) => {
      if (event?.target?.dataset?.editorUiOnly) return;
      dirty = true;
      if (indicator) indicator.textContent = 'Ungespeicherte Änderungen';
    };
    editor.addEventListener('input', setDirty);
    editor.addEventListener('change', setDirty);
    const blockTools = editor.querySelector('[data-editor-block-tools]');
    const blockBody = editor.querySelector('#edit-body');
    const blockFormat = editor.querySelector('#edit-body-format');
    if (blockTools && blockBody && blockFormat) {
      const templates = {
        heading: '# Überschrift',
        list: '- Listenpunkt',
        quote: '> Zitat',
        faq: ':::block faq {"frage":"Frage","antwort":"Antwort"}',
        'opening-hours': ':::block opening-hours {"timezone":"Europe/Berlin","week":{}}',
        person: ':::block person {"name":"Name","lebensdaten":"Lebensdaten","text":"Beschreibung","quelle":"Quelle"}',
        'source-note': ':::block source-note {"beleg":"Beleg","hinweis":"Hinweis"}',
        'media-transcript': ':::block media-transcript {"medium":"Medientitel und ggf. Zeitbereich","text":"Redaktionell geprüfte Textalternative"}',
        cta: ':::block cta {"label":"Mehr erfahren","content_id":"00000000000000000000000000000000"}',
        teaser: ':::block teaser {"title":"Empfehlungen","ids":["00000000000000000000000000000000"]}',
        related: ':::block related {"title":"Weiterlesen","ids":["00000000000000000000000000000000"]}',
        'related-auto': ':::block related {"title":"Weiterlesen","mode":"auto","source_id":"00000000000000000000000000000000","limit":6}',
        gallery: ':::block gallery {"title":"Bildergalerie","ids":["00000000000000000000000000000000"]}',
        'content-list': ':::block content-list {"title":"Aktuelle Beiträge","type":"post","sort":"published_desc","limit":6}',
      };
      const blockType = blockTools.querySelector('[data-editor-block-type]');
      const status = blockTools.querySelector('[data-editor-block-status]');
      blockTools.hidden = false;
      blockTools.querySelector('[data-editor-block-insert]').addEventListener('click', () => {
        if (blockFormat.value !== 'structured') {
          status.textContent = 'Bitte zuerst das Textformat „Strukturierter Text“ auswählen.';
          return;
        }
        const template = templates[blockType.value];
        if (!Object.hasOwn(templates, blockType.value)) {
          status.textContent = 'Der gewählte Block ist nicht verfügbar.';
          return;
        }
        const text = blockBody.value;
        const nextLine = text.indexOf('\n', blockBody.selectionEnd);
        const position = nextLine === -1 ? text.length : nextLine;
        const prefix = position > 0 ? '\n\n' : '';
        const suffix = position < text.length ? '\n' : '';
        const addition = prefix + template + suffix;
        const result = text.slice(0, position) + addition + text.slice(position);
        if (result.length > blockBody.maxLength || new TextEncoder().encode(result).length > 200000) {
          status.textContent = 'Der Block passt nicht mehr in den zulässigen Textumfang.';
          return;
        }
        blockBody.value = result;
        blockBody.focus();
        blockBody.setSelectionRange(position + prefix.length, position + prefix.length + template.length);
        blockBody.dispatchEvent(new Event('input', { bubbles: true }));
        status.textContent = 'Block eingefügt. Bitte den Vorlagentext ersetzen und die Vorschau prüfen.';
      });
    }
    const visual = editor.querySelector('[data-visual-blocks]');
    if (visual && blockBody && blockFormat) {
      const toggle = visual.querySelector('[data-visual-toggle]');
      const refresh = visual.querySelector('[data-visual-refresh]');
      const undo = visual.querySelector('[data-visual-undo]');
      const list = visual.querySelector('[data-visual-list]');
      const status = visual.querySelector('[data-visual-status]');
      const fields = {
        faq: { frage: 'Frage', antwort: 'Antwort' },
        person: { name: 'Name', lebensdaten: 'Lebensdaten', text: 'Beschreibung', quelle: 'Quelle' },
        'source-note': { beleg: 'Beleg', hinweis: 'Hinweis' },
        'media-transcript': { medium: 'Medientitel / Zeitbereich', text: 'Geprüfte Textalternative' },
        cta: { label: 'Linktext', content_id: 'Inhaltskennung (32 Zeichen)' },
        teaser: { title: 'Überschrift', ids: 'Inhaltskennungen (kommagetrennt)' },
        related: { title: 'Überschrift', ids: 'Inhaltskennungen (kommagetrennt)' },
        'related-auto': { title: 'Überschrift', mode: 'Modus (auto)', source_id: 'Quell-Inhaltskennung (32 Zeichen)', limit: 'Anzahl (1–12)' },
        gallery: { title: 'Überschrift', ids: 'Medienkennungen (kommagetrennt)' },
        'content-list': { title: 'Überschrift', type: 'Typ (page, post, project, topic, place, person, service, collection, chapter)',
          sort: 'Sortierung (published_desc, published_asc, title_asc, title_desc)', limit: 'Anzahl (1–12)' },
      };
      let blocks = [];
      let history = [];
      let open = false;
      let syncing = false;
      const pendingHours = new Set();
      const discardPendingHours = () => {
        if (pendingHours.size) {
          if (!confirm('Nicht übernommene Wochenpläne verwerfen?')) return false;
          pendingHours.clear();
          render();
        }
        return true;
      };
      const parseBlocks = (text) => {
        const lines = text.split('\n');
        const result = [];
        for (let index = 0; index < lines.length;) {
          const line = lines[index];
          let kind = 'Text';
          let end = index + 1;
          if (line.trim().startsWith('```')) {
            kind = 'Code';
            while (end < lines.length && !lines[end].trim().startsWith('```')) end++;
            if (end < lines.length) end++;
          } else if (line.trim() === '') {
            kind = 'Abstand';
            while (end < lines.length && lines[end].trim() === '') end++;
          } else if (/^#{1,3}[ \t]+/.test(line)) kind = 'Überschrift';
          else if (/^> /.test(line)) kind = 'Zitat';
          else if (/^\s*:::block(?:[ \t]|$)/.test(line)) kind = 'Funktionsblock';
          else if (/^\s*!\[|^\s*!\{decorative\}/.test(line)) kind = 'Bild';
          else {
            const listKind = (value) => /^\s*[-*][ \t]+.+/.test(value) ? 'Aufzählung'
              : (/^\s*[0-9]+\.[ \t]+.+/.test(value) ? 'Nummerierte Liste' : '');
            kind = listKind(line) || 'Text';
            if (kind !== 'Text') {
              while (end < lines.length && listKind(lines[end]) === kind) end++;
            } else {
              while (end < lines.length && lines[end].trim() !== ''
                && !lines[end].trim().startsWith('```')
                && !/^#{1,3}[ \t]+|^> |^\s*:::block(?:[ \t]|$)|^\s*!\[|^\s*!\{decorative\}/.test(lines[end])
                && !listKind(lines[end])) end++;
            }
          }
          result.push({ kind, text: lines.slice(index, end).join('\n') });
          index = end;
        }
        return result;
      };
      const functionalFields = (text) => {
        const match = /^([ \t]*:::block[ \t]+(faq|person|source-note|cta|teaser|related|content-list|gallery)[ \t]+)(\{.*\})([ \t]*)$/.exec(text);
        if (!match) return null;
        let data;
        try { data = JSON.parse(match[3]); } catch { return null; }
        const fieldKey = match[2] === 'related' && data?.mode === 'auto' ? 'related-auto' : match[2];
        const names = Object.keys(fields[fieldKey]);
        if (!data || Array.isArray(data) || typeof data !== 'object'
          || Object.keys(data).length !== names.length || names.some((name) => name === 'ids'
            ? !Array.isArray(data[name]) || data[name].some(id => typeof id !== 'string')
            : name === 'limit' ? !Number.isInteger(data[name]) : typeof data[name] !== 'string')
          || JSON.stringify(data) !== match[3]) return null;
        return { prefix: match[1], suffix: match[4], names, data, labels: fields[fieldKey] };
      };
      const hoursDays = {
        mon: 'Montag', tue: 'Dienstag', wed: 'Mittwoch', thu: 'Donnerstag',
        fri: 'Freitag', sat: 'Samstag', sun: 'Sonntag',
      };
      const openingHours = (text) => {
        const match = /^([ \t]*:::block[ \t]+opening-hours[ \t]+)(\{.*\})([ \t]*)$/.exec(text);
        if (!match) return null;
        let data;
        try { data = JSON.parse(match[2]); } catch { return null; }
        const week = data?.week;
        if (!data || Array.isArray(data) || typeof data !== 'object'
          || typeof data.timezone !== 'string' || !week || Array.isArray(week) || typeof week !== 'object'
          || Object.keys(week).some((day) => !Object.hasOwn(hoursDays, day))
          || Object.values(week).some((ranges) => !Array.isArray(ranges) || ranges.length > 8
            || ranges.some((range) => !Array.isArray(range) || range.length !== 2
              || range.some((time) => typeof time !== 'string')))
          || JSON.stringify(data) !== match[2]) return null;
        return { prefix: match[1], suffix: match[3], data };
      };
      const parseHours = (value) => {
        if (value.trim() === '') return [];
        const entries = value.split(',');
        if (entries.length > 8) return null;
        let previous = -1;
        const result = [];
        for (const entry of entries) {
          const match = /^\s*((?:[01][0-9]|2[0-3]):[0-5][0-9])\s*-\s*((?:(?:[01][0-9]|2[0-3]):[0-5][0-9]|24:00))\s*$/.exec(entry);
          if (!match) return null;
          const minutes = (time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3));
          const from = minutes(match[1]);
          const until = minutes(match[2]);
          if (from < previous || from >= until) return null;
          result.push([match[1], match[2]]);
          previous = until;
        }
        return result;
      };
      const button = (label, action) => {
        const element = document.createElement('button');
        element.type = 'button';
        element.textContent = label;
        element.addEventListener('click', action);
        return element;
      };
      const write = (value) => {
        if (value.length > blockBody.maxLength || new TextEncoder().encode(value).length > 200000) {
          status.textContent = 'Die Änderung überschreitet den zulässigen Textumfang und wurde nicht übernommen.';
          return false;
        }
        if (value === blockBody.value) return true;
        history.push(blockBody.value);
        if (history.length > 20) history.shift();
        blockBody.value = value;
        syncing = true;
        blockBody.dispatchEvent(new Event('input', { bubbles: true }));
        syncing = false;
        undo.hidden = false;
        status.textContent = 'Block geändert. Bitte die Fassung speichern und die Vorschau prüfen.';
        return true;
      };
      const render = () => {
        blocks = parseBlocks(blockBody.value);
        list.replaceChildren();
        if (blocks.length > 500) {
          open = false;
          list.hidden = true;
          refresh.hidden = true;
          toggle.textContent = 'Blockansicht öffnen';
          status.textContent = 'Die Blockansicht unterstützt höchstens 500 Blöcke. Bitte das Inhaltsfeld verwenden.';
          return;
        }
        blocks.forEach((block, index) => {
          const group = document.createElement('fieldset');
          const legend = document.createElement('legend');
          legend.textContent = `${index + 1}. ${block.kind}`;
          group.append(legend);
          const functional = block.kind === 'Funktionsblock' ? functionalFields(block.text) : null;
          const hours = block.kind === 'Funktionsblock' ? openingHours(block.text) : null;
          if (functional) {
            functional.names.forEach((name) => {
              const label = document.createElement('label');
              const input = document.createElement('input');
              input.type = 'text';
              input.value = Array.isArray(functional.data[name]) ? functional.data[name].join(', ') : String(functional.data[name]);
              label.textContent = functional.labels[name];
              label.append(input);
              input.addEventListener('input', () => {
                const old = functional.data[name];
                let nextValue = input.value;
                if (name === 'ids') {
                  nextValue = input.value.split(',').map(value => value.trim()).filter(Boolean);
                  if (!nextValue.length || nextValue.length > 12 || new Set(nextValue).size !== nextValue.length || nextValue.some(value => !/^[a-f0-9]{32}$/.test(value))) {
                    status.textContent = 'Bitte 1–12 unterschiedliche Inhaltskennungen mit je 32 Hex-Zeichen eingeben.'; return;
                  }
                } else if (name === 'limit') {
                  nextValue = Number(input.value);
                  if (!Number.isInteger(nextValue) || nextValue < 1 || nextValue > 12) { status.textContent = 'Bitte Anzahl 1–12 eingeben.'; return; }
                } else if (['content_id','source_id'].includes(name) && !/^[a-f0-9]{32}$/.test(nextValue)) {
                  status.textContent = 'Bitte eine gültige Inhaltskennung (32 Hex-Zeichen) eingeben.'; return;
                } else if (name === 'mode' && nextValue !== 'auto') {
                  status.textContent = 'Dieser Beziehungsmodus ist auto.'; return;
                } else if (name === 'type' && !['page','post','project','topic','place','person','service','collection','chapter'].includes(nextValue)) {
                  status.textContent = 'Bitte einen unterstützten Inhaltstyp eingeben.'; return;
                } else if (name === 'sort' && !['published_desc','published_asc','title_asc','title_desc'].includes(nextValue)) {
                  status.textContent = 'Bitte eine unterstützte Sortierung eingeben.'; return;
                }
                functional.data[name] = nextValue;
                const updated = functional.prefix + JSON.stringify(functional.data) + functional.suffix;
                const previous = block.text;
                block.text = updated;
                if (!write(blocks.map((item) => item.text).join('\n'))) {
                  block.text = previous;
                  functional.data[name] = old;
                  input.value = Array.isArray(old) ? old.join(', ') : String(old);
                }
              });
              group.append(label);
            });
          } else if (hours) {
            const help = document.createElement('p');
            help.textContent = `Wochenplan (${hours.data.timezone}): z. B. 08:00-12:00, 13:00-17:00. `
              + 'Leere Tage sind geschlossen. Änderungen müssen übernommen werden; weitere Angaben bleiben erhalten.';
            group.append(help);
            const inputs = {};
            const applied = {};
            Object.entries(hoursDays).forEach(([day, name]) => {
              const label = document.createElement('label');
              const input = document.createElement('input');
              input.type = 'text';
              input.value = (hours.data.week[day] ?? []).map((range) => range.join('-')).join(', ');
              applied[day] = input.value;
              label.textContent = name;
              label.append(input);
              input.addEventListener('input', () => {
                if (Object.keys(inputs).some((key) => inputs[key].value !== applied[key])) pendingHours.add(group);
                else pendingHours.delete(group);
                status.textContent = pendingHours.size ? 'Ein Wochenplan wurde noch nicht übernommen.'
                  : 'Keine ausstehenden Wochenplanänderungen.';
              });
              inputs[day] = input;
              group.append(label);
            });
            group.append(button('Wochenplan übernehmen', () => {
              const week = { ...hours.data.week };
              for (const [day, input] of Object.entries(inputs)) {
                const ranges = parseHours(input.value);
                if (ranges === null) {
                  status.textContent = `${hoursDays[day]}: Bitte bis zu acht aufsteigende, `
                    + 'nicht überlappende Zeitspannen im Format 08:00-12:00 angeben.';
                  input.focus();
                  return;
                }
                if (ranges.length > 0 || Object.hasOwn(week, day)) week[day] = ranges;
              }
              const data = { ...hours.data, week };
              const previous = block.text;
              block.text = hours.prefix + JSON.stringify(data) + hours.suffix;
              if (!write(blocks.map((item) => item.text).join('\n'))) {
                block.text = previous;
                return;
              }
              hours.data = data;
              Object.entries(inputs).forEach(([day, input]) => { applied[day] = input.value; });
              pendingHours.delete(group);
              status.textContent = 'Wochenplan übernommen. Bitte die Fassung speichern und die Vorschau prüfen.';
            }));
          } else {
            const label = document.createElement('label');
            const input = document.createElement('textarea');
            label.textContent = block.kind === 'Abstand' ? 'Leerzeilen' : 'Blockinhalt';
            input.rows = Math.max(2, Math.min(10, block.text.split('\n').length + 1));
            input.value = block.text;
            label.append(input);
            input.addEventListener('input', () => {
              const previous = block.text;
              block.text = input.value;
              if (!write(blocks.map((item) => item.text).join('\n'))) {
                block.text = previous;
                input.value = previous;
              }
            });
            group.append(label);
          }
          const actions = document.createElement('div');
          const move = (offset) => {
            const next = index + offset;
            if (next < 0 || next >= blocks.length) return;
            if (!discardPendingHours()) return;
            [blocks[index], blocks[next]] = [blocks[next], blocks[index]];
            if (write(blocks.map((item) => item.text).join('\n'))) render();
            else [blocks[index], blocks[next]] = [blocks[next], blocks[index]];
          };
          const up = button('Nach oben', () => move(-1));
          const down = button('Nach unten', () => move(1));
          up.setAttribute('aria-label', `Block ${index + 1} nach oben`);
          down.setAttribute('aria-label', `Block ${index + 1} nach unten`);
          up.disabled = index === 0;
          down.disabled = index === blocks.length - 1;
          const add = button('Textblock danach', () => {
            if (!discardPendingHours()) return;
            blocks.splice(index + 1, 0, { kind: 'Text', text: '\nNeuer Text\n' });
            if (write(blocks.map((item) => item.text).join('\n'))) {
              render();
              status.textContent = 'Textblock eingefügt. Bitte „Neuer Text“ ersetzen und die Fassung speichern.';
            } else blocks.splice(index + 1, 1);
          });
          const remove = button('Entfernen', () => {
            if (!confirm(`${block.kind} und seinen Inhalt entfernen?`)) return;
            if (!discardPendingHours()) return;
            blocks.splice(index, 1);
            if (write(blocks.map((item) => item.text).join('\n'))) render();
            else blocks.splice(index, 0, block);
          });
          add.setAttribute('aria-label', `Textblock nach Block ${index + 1} einfügen`);
          remove.setAttribute('aria-label', `Block ${index + 1} entfernen`);
          actions.append(up, down, add, remove);
          group.append(actions);
          list.append(group);
        });
      };
      visual.hidden = false;
      toggle.addEventListener('click', () => {
        if (open) {
          if (!discardPendingHours()) return;
          open = false;
          list.hidden = true;
          refresh.hidden = true;
          toggle.textContent = 'Blockansicht öffnen';
        } else if (blockFormat.value !== 'structured') {
          status.textContent = 'Bitte zuerst das Textformat „Strukturierter Text“ auswählen.';
        } else {
          open = true;
          list.hidden = false;
          refresh.hidden = false;
          toggle.textContent = 'Blockansicht schließen';
          status.textContent = 'Blockansicht geöffnet; der vorhandene Text bleibt unverändert.';
          render();
        }
      });
      refresh.addEventListener('click', () => {
        if (!open) return;
        if (!discardPendingHours()) return;
        render();
        if (open) status.textContent = 'Blöcke anhand des aktuellen Texts neu eingeteilt.';
      });
      undo.addEventListener('click', () => {
        if (!history.length || !discardPendingHours()) return;
        const previous = history.pop();
        if (previous === undefined) return;
        blockBody.value = previous;
        syncing = true;
        blockBody.dispatchEvent(new Event('input', { bubbles: true }));
        syncing = false;
        undo.hidden = history.length === 0;
        status.textContent = 'Letzte Blockänderung rückgängig gemacht. Bitte die Fassung speichern.';
        if (open) render();
      });
      editor.addEventListener('input', (event) => {
        if (!syncing && (event.target === blockBody || event.target === editor)) {
          const discardedHours = pendingHours.size > 0;
          pendingHours.clear();
          history = [];
          undo.hidden = true;
          if (open && blockFormat.value !== 'structured') {
            open = false;
            list.hidden = true;
            refresh.hidden = true;
            toggle.textContent = 'Blockansicht öffnen';
            status.textContent = 'Die Blockansicht wurde geschlossen; der Text bleibt unverändert.';
          } else if (open) render();
          if (discardedHours) status.textContent = 'Nicht übernommene Wochenpläne wurden durch die Textänderung verworfen.';
        }
      });
      blockFormat.addEventListener('change', () => {
        if (open && blockFormat.value !== 'structured') {
          const discardedHours = pendingHours.size > 0;
          pendingHours.clear();
          open = false;
          list.hidden = true;
          refresh.hidden = true;
          toggle.textContent = 'Blockansicht öffnen';
          status.textContent = discardedHours ? 'Nicht übernommene Wochenpläne wurden durch den Formatwechsel verworfen.'
            : 'Die Blockansicht wurde geschlossen; der Text bleibt unverändert.';
        }
      });
      editor.addEventListener('submit', (event) => {
        if (pendingHours.size) {
          event.preventDefault();
          status.textContent = 'Bitte alle geänderten Wochenpläne übernehmen oder verwerfen, bevor Sie fortfahren.';
        }
      });
    }
    const backupControls = () => Array.from(editor.elements).filter((field) => field.name && !field.dataset?.editorUiOnly
      && (field.tagName === 'TEXTAREA' || field.tagName === 'SELECT'
        || (field.tagName === 'INPUT' && !['hidden', 'password', 'file', 'submit', 'button'].includes(field.type))));
    const backupKind = (field) => field.tagName === 'SELECT' && field.multiple ? 'multiple' : field.type;
    const backupVersion = () => editor.elements.namedItem('version_no').value;
    const backupSnapshot = () => ({
      version: backupVersion(),
      fields: backupControls().map((field) => ({
        name: field.name, kind: backupKind(field),
        value: backupKind(field) === 'multiple' ? Array.from(field.selectedOptions, (option) => option.value)
          : (['checkbox', 'radio'].includes(field.type) ? field.checked : field.value),
      })),
    });
    // Media options represent a bounded result page; known IDs from an explicit backup
    // restore remain eligible for form submission even when absent from that page.
    const backupMediaId = (field, value) =>
      ['media_ids[]', 'cover_media_id'].includes(field.name) && /^[a-f0-9]{32}$/.test(value);
    const backupHasOption = (field, value) =>
      Array.from(field.options).some((option) => option.value === value) || backupMediaId(field, value);
    const backupEnsureOption = (field, value) => {
      if (!backupMediaId(field, value) || Array.from(field.options).some((option) => option.value === value)) return;
      const option = document.createElement('option');
      option.value = value;
      option.textContent = 'Gesicherte Medienkennung: ' + value;
      field.append(option);
    };
    const backupMatches = (saved) => {
      const fields = backupControls();
      return saved?.version === backupVersion() && Array.isArray(saved.fields)
        && saved.fields.length === fields.length && fields.every((field, index) => {
          const item = saved.fields[index];
          if (!item || item.name !== field.name || item.kind !== backupKind(field)) return false;
          if (item.kind === 'multiple') {
            return Array.isArray(item.value) && item.value.length <= 100
              && item.value.every((value) => typeof value === 'string' && backupHasOption(field, value));
          }
          if (['checkbox', 'radio'].includes(item.kind)) return typeof item.value === 'boolean';
          return typeof item.value === 'string'
            && (field.tagName !== 'SELECT' || backupHasOption(field, item.value));
        });
    };
    const backupApply = (saved) => {
      backupControls().forEach((field, index) => {
        const item = saved.fields[index];
        if (item.kind === 'multiple') {
          item.value.forEach((value) => backupEnsureOption(field, value));
          Array.from(field.options).forEach((option) => { option.selected = item.value.includes(option.value); });
        } else if (['checkbox', 'radio'].includes(item.kind)) field.checked = item.value;
        else {
          if (field.tagName === 'SELECT') backupEnsureOption(field, item.value);
          field.value = item.value;
        }
      });
    };
    const backup = editor.querySelector('[data-editor-backup]');
    if (backup && editor.dataset.editorBackupKey) {
      const toggle = backup.querySelector('[data-editor-backup-toggle]');
      const restore = backup.querySelector('[data-editor-backup-restore]');
      const show = backup.querySelector('[data-editor-backup-show]');
      const remove = backup.querySelector('[data-editor-backup-delete]');
      const status = backup.querySelector('[data-editor-backup-status]');
      const content = backup.querySelector('[data-editor-backup-content]');
      const key = `hybrid-cms-editor-backup:${editor.dataset.editorBackupKey}`;
      const enabledKey = `${key}:enabled`;
      let active = false;
      let pending = null;
      let timer;
      const displayPending = () => {
        const exists = pending !== null;
        restore.hidden = !exists || pending.version !== backupVersion();
        show.hidden = !exists;
        remove.hidden = !exists;
        if (exists) {
          status.textContent = pending.version === backupVersion()
            ? 'Eine Tab-Sicherung ist vorhanden. Vor weiteren Sicherungen wiederherstellen oder löschen.'
            : 'Eine Sicherung einer anderen Fassung ist vorhanden. Sie kann angesehen oder gelöscht, aber nicht automatisch übernommen werden.';
        }
      };
      const writeBackup = () => {
        clearTimeout(timer);
        if (!active || pending !== null) return;
        try {
          sessionStorage.setItem(key, JSON.stringify(backupSnapshot()));
          status.textContent = 'Eingaben in diesem Tab zwischengespeichert; nicht auf dem Server gespeichert.';
          remove.hidden = false;
        } catch {
          active = false;
          toggle.textContent = 'Tab-Sicherung aktivieren';
          status.textContent = 'Tab-Sicherung fehlgeschlagen. Bitte die Eingaben regulär speichern.';
        }
      };
      const scheduleBackup = () => {
        if (!active || pending !== null) return;
        clearTimeout(timer);
        status.textContent = 'Tab-Sicherung ausstehend …';
        timer = setTimeout(writeBackup, 1000);
      };
      backup.hidden = false;
      try {
        const raw = sessionStorage.getItem(key);
        if (raw !== null) {
          const parsed = JSON.parse(raw);
          if (!parsed || typeof parsed.version !== 'string' || !Array.isArray(parsed.fields)) {
            throw new Error('Ungültige Tab-Sicherung');
          }
          pending = parsed;
        }
        active = sessionStorage.getItem(enabledKey) === '1';
        toggle.textContent = active ? 'Tab-Sicherung ausschalten' : 'Tab-Sicherung aktivieren';
        displayPending();
      } catch {
        toggle.disabled = true;
        remove.hidden = false;
        status.textContent = 'Tab-Sicherung ist nicht verfügbar oder beschädigt. Bitte Eingaben regulär speichern.';
      }
      toggle.addEventListener('click', () => {
        try {
          active = !active;
          sessionStorage.setItem(enabledKey, active ? '1' : '0');
          toggle.textContent = active ? 'Tab-Sicherung ausschalten' : 'Tab-Sicherung aktivieren';
          if (active && pending === null) scheduleBackup();
          else if (!active) {
            clearTimeout(timer);
            status.textContent = 'Tab-Sicherung ausgeschaltet; vorhandene Sicherungen bleiben bis zum Löschen erhalten.';
          }
        } catch {
          active = false;
          status.textContent = 'Tab-Sicherung konnte nicht aktiviert werden.';
        }
      });
      restore.addEventListener('click', () => {
        if (!backupMatches(pending)) {
          status.textContent = 'Die Sicherung passt nicht mehr zu diesem Formular. Bitte ansehen und manuell übernehmen.';
          return;
        }
        if (!confirm('Aktuelle Eingaben durch die Tab-Sicherung ersetzen?')) return;
        backupApply(pending);
        pending = null;
        displayPending();
        content.hidden = true;
        editor.dispatchEvent(new Event('input', { bubbles: true }));
        status.textContent = 'Sicherung wiederhergestellt. Bitte Änderungen auf dem Server speichern.';
      });
      show.addEventListener('click', () => {
        content.textContent = JSON.stringify(pending, null, 2);
        content.hidden = false;
      });
      remove.addEventListener('click', () => {
        if (!confirm('Die Tab-Sicherung endgültig löschen?')) return;
        try {
          sessionStorage.removeItem(key);
          pending = null;
          content.textContent = '';
          content.hidden = true;
          restore.hidden = true;
          show.hidden = true;
          remove.hidden = true;
          toggle.disabled = false;
          status.textContent = 'Tab-Sicherung gelöscht.';
        } catch {
          status.textContent = 'Tab-Sicherung konnte nicht gelöscht werden.';
        }
      });
      editor.addEventListener('input', scheduleBackup);
      editor.addEventListener('change', scheduleBackup);
      window.addEventListener('beforeunload', writeBackup);
    }
    const serverBackup = editor.querySelector('[data-editor-server-backup]');
    if (serverBackup && typeof fetch === 'function' && typeof URLSearchParams !== 'undefined') {
      const toggle = serverBackup.querySelector('[data-server-backup-toggle]');
      const restore = serverBackup.querySelector('[data-server-backup-restore]');
      const show = serverBackup.querySelector('[data-server-backup-show]');
      const remove = serverBackup.querySelector('[data-server-backup-delete]');
      const status = serverBackup.querySelector('[data-server-backup-status]');
      const content = serverBackup.querySelector('[data-server-backup-content]');
      let active = false;
      let busy = false;
      let pending = false;
      let stored = null;
      let revision = '';
      let queued = false;
      let timer;
      const updateButtons = () => {
        toggle.disabled = busy;
        restore.hidden = !pending || !stored || stored.version !== backupVersion();
        restore.disabled = busy;
        show.hidden = !stored;
        show.disabled = busy;
        remove.hidden = !stored;
        remove.disabled = busy;
        toggle.textContent = active ? 'Server-Sicherung ausschalten' : 'Server-Sicherung aktivieren';
      };
      const request = async (action, extra = {}) => {
        const parameters = new URLSearchParams({
          csrf: editor.elements.namedItem('csrf').value,
          content_id: editor.elements.namedItem('content_id').value,
          action, revision, ...extra,
        });
        const response = await fetch('admin-editor-autosave.php', {
          method: 'POST', credentials: 'same-origin', body: parameters,
        });
        const payload = await response.json();
        if (!response.ok) throw new Error(payload.error || 'Die Server-Sicherung konnte nicht bestätigt werden.');
        return payload.data;
      };
      const schedule = () => {
        if (!active || pending) return;
        if (busy) {
          queued = true;
          return;
        }
        clearTimeout(timer);
        status.textContent = 'Server-Sicherung ausstehend …';
        timer = setTimeout(write, 1000);
      };
      const write = async () => {
        if (!active || pending || busy) return;
        busy = true;
        queued = false;
        updateButtons();
        const snapshot = backupSnapshot();
        try {
          const result = await request('save', { version_no: snapshot.version, snapshot: JSON.stringify(snapshot) });
          if (!result || typeof result.revision !== 'string') throw new Error('Ungültige Server-Antwort.');
          revision = result.revision;
          stored = snapshot;
          status.textContent = 'Eingaben auf dem Server zwischengespeichert; noch nicht als Fassung gespeichert.';
        } catch (error) {
          active = false;
          queued = false;
          status.textContent = `${error.message} Bitte den Stand vor einem erneuten Versuch prüfen.`;
        } finally {
          busy = false;
          updateButtons();
          if (queued) schedule();
        }
      };
      toggle.addEventListener('click', async () => {
        if (active) {
          active = false;
          clearTimeout(timer);
          status.textContent = 'Server-Sicherung ausgeschaltet; vorhandene Sicherungen bleiben erhalten.';
          updateButtons();
          return;
        }
        busy = true;
        updateButtons();
        try {
          const result = await request('read');
          if (result === null) {
            stored = null;
            revision = '';
            pending = false;
            status.textContent = 'Server-Sicherung aktiviert. Änderungen werden nach einer kurzen Pause gesichert.';
          } else {
            if (typeof result.snapshot_json !== 'string' || typeof result.revision !== 'string') {
              throw new Error('Die Server-Sicherung ist beschädigt.');
            }
            stored = JSON.parse(result.snapshot_json);
            if (!stored || typeof stored.version !== 'string' || !Array.isArray(stored.fields)) {
              throw new Error('Die Server-Sicherung ist beschädigt.');
            }
            revision = result.revision;
            pending = true;
            status.textContent = stored.version === backupVersion()
              ? 'Eine Server-Sicherung ist vorhanden. Vor weiteren Sicherungen übernehmen oder löschen.'
              : 'Eine Sicherung einer anderen Fassung ist vorhanden. Sie kann angesehen oder gelöscht werden.';
          }
          active = true;
        } catch (error) {
          active = false;
          status.textContent = `Server-Sicherung nicht verfügbar: ${error.message}`;
        } finally {
          busy = false;
          updateButtons();
          if (active && !pending && dirty) schedule();
        }
      });
      restore.addEventListener('click', () => {
        if (!backupMatches(stored)) {
          status.textContent = 'Die Sicherung passt nicht mehr zu diesem Formular. Bitte ansehen und manuell übernehmen.';
          return;
        }
        if (!confirm('Aktuelle Eingaben durch die Server-Sicherung ersetzen?')) return;
        backupApply(stored);
        pending = false;
        content.hidden = true;
        editor.dispatchEvent(new Event('input', { bubbles: true }));
        status.textContent = 'Sicherung übernommen. Bitte die Fassung regulär speichern.';
        updateButtons();
      });
      show.addEventListener('click', () => {
        content.textContent = JSON.stringify(stored, null, 2);
        content.hidden = false;
      });
      remove.addEventListener('click', async () => {
        if (!confirm('Die Server-Sicherung endgültig löschen?')) return;
        clearTimeout(timer);
        busy = true;
        updateButtons();
        try {
          await request('delete');
          revision = '';
          stored = null;
          pending = false;
          content.textContent = '';
          content.hidden = true;
          status.textContent = 'Server-Sicherung gelöscht.';
        } catch (error) {
          active = false;
          status.textContent = `${error.message} Bitte den Stand vor einem erneuten Versuch prüfen.`;
        } finally {
          busy = false;
          updateButtons();
        }
      });
      editor.addEventListener('input', schedule);
      editor.addEventListener('change', schedule);
      serverBackup.hidden = false;
      updateButtons();
    }
    const livePreview = editor.querySelector('[data-live-preview]');
    if (livePreview && typeof fetch === 'function' && typeof AbortController !== 'undefined'
        && typeof FormData !== 'undefined' && typeof FormData.prototype.set === 'function') {
      const toggle = livePreview.querySelector('[data-live-preview-toggle]');
      const frame = livePreview.querySelector('[data-live-preview-frame]');
      const status = livePreview.querySelector('[data-live-preview-status]');
      let active = false;
      let timer;
      let controller;
      let generation = 0;
      const refresh = () => {
        clearTimeout(timer);
        controller?.abort();
        const current = ++generation;
        if (!active) return;
        status.textContent = 'Live-Vorschau wird aktualisiert …';
        timer = setTimeout(async () => {
          controller = new AbortController();
          const data = new FormData();
          ['csrf', 'content_id', 'version_no', 'title', 'summary', 'body', 'body_format'].forEach((name) => {
            const field = editor.elements.namedItem(name);
            if (field) data.set(name, field.value);
          });
          try {
            const response = await fetch('preview-unsaved.php', {
              method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', signal: controller.signal,
            });
            if (!response.ok || !(response.headers.get('content-type') || '').includes('text/html')
                || response.headers.get('x-cms-preview') !== 'unsaved-v1') {
              throw new Error('Vorschau konnte nicht geladen werden');
            }
            const html = await response.text();
            // The authenticated endpoint marks a successful rendering independent
            // of translated notice text (native and operator-pinned templates).
            const head = /<head(?:\s[^>]*)?>/i;
            if (!head.test(html)) throw new Error('Ungültige Vorschau');
            if (!active || current !== generation) return;
            const policy = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; '
              + 'style-src \'self\'; font-src \'self\'; form-action \'none\'; base-uri \'none\'">'
              + '<meta name="referrer" content="no-referrer">';
            frame.srcdoc = html.replace(head, (tag) => tag + policy);
            frame.hidden = false;
            status.textContent = 'Aktuelle Textvorschau. Medien, Themen und Zusatzfelder sind nicht enthalten; es wird nichts gespeichert.';
          } catch (error) {
            if (!active || current !== generation || error.name === 'AbortError') return;
            frame.hidden = true;
            frame.removeAttribute('srcdoc');
            status.textContent = 'Live-Vorschau nicht verfügbar. Bitte Eingaben und Anmeldung prüfen und erneut versuchen.';
          }
        }, 600);
      };
      toggle.hidden = false;
      toggle.addEventListener('click', () => {
        active = !active;
        toggle.textContent = active ? 'Live-Vorschau ausschalten' : 'Live-Vorschau aktivieren';
        if (!active) {
          frame.hidden = true;
          frame.removeAttribute('srcdoc');
          status.textContent = 'Live-Vorschau ausgeschaltet.';
        }
        refresh();
      });
      editor.addEventListener('input', refresh);
      editor.addEventListener('change', refresh);
    }
    editor.addEventListener('submit', (event) => {
      if (!event.defaultPrevented && !event.submitter?.hasAttribute('data-editor-preview')) dirty = false;
    });
    document.querySelectorAll('[data-editor-publish]').forEach((form) => {
      form.addEventListener('submit', (event) => {
        const action = form.dataset.editorPublish === 'schedule' ? 'planen' : 'veröffentlichen';
        if (dirty && !confirm(`Ungespeicherte Änderungen gehen verloren. Die gespeicherte Fassung ${action}?`)) {
          event.preventDefault();
        } else {
          dirty = false;
        }
      });
    });
    window.addEventListener('beforeunload', (event) => {
      if (dirty) event.preventDefault();
    });
  }

  const catalogDialog = document.querySelector('[data-media-dialog]');
  if (catalogDialog && typeof catalogDialog.showModal === 'function') {
    document.documentElement.dataset.mediaDialog = 'available';
    document.querySelectorAll('[data-media-tabs]').forEach((tabSet) => {
      const tabs = Array.from(tabSet.querySelectorAll('[data-media-tab-button]'));
      const panels = Array.from(tabSet.querySelectorAll('[data-media-tab-panel]'));
      if (tabs.length === 0 || panels.length === 0) return;
      const selectTab = (selectedTab, focus = false) => {
        tabs.forEach((tab) => {
          const selected = tab === selectedTab;
          tab.hidden = false;
          tab.setAttribute('aria-selected', selected ? 'true' : 'false');
          tab.tabIndex = selected ? 0 : -1;
        });
        panels.forEach((panel) => {
          panel.hidden = panel.dataset.mediaTabPanel !== selectedTab.dataset.mediaTabButton;
        });
        if (focus) selectedTab.focus();
      };
      tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectTab(tab));
        tab.addEventListener('keydown', (event) => {
          let nextIndex = index;
          if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
          else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
          else if (event.key === 'Home') nextIndex = 0;
          else if (event.key === 'End') nextIndex = tabs.length - 1;
          else return;
          event.preventDefault();
          selectTab(tabs[nextIndex], true);
        });
      });
      selectTab(tabs.find((tab) => tab.dataset.mediaTabButton === tabSet.dataset.mediaInitialTab) ?? tabs[0]);
    });
    const dialogTitle = catalogDialog.querySelector('[data-media-dialog-title]');
    const dialogContent = catalogDialog.querySelector('[data-media-dialog-content]');
    const closeButton = catalogDialog.querySelector('[data-media-dialog-close]');
    let movedDetails = null;
    let detailsPlaceholder = null;
    let opener = null;
    const restoreDetails = () => {
      if (movedDetails && detailsPlaceholder?.parentNode) {
        movedDetails.open = false;
        detailsPlaceholder.parentNode.insertBefore(movedDetails, detailsPlaceholder);
        detailsPlaceholder.remove();
      }
      movedDetails = null;
      detailsPlaceholder = null;
      opener?.focus();
      opener = null;
    };
    document.querySelectorAll('[data-media-dialog-open]').forEach((button) => {
      button.hidden = false;
      button.addEventListener('click', () => {
        const card = button.closest('[data-media-card]');
        const details = card?.querySelector('[data-media-details]');
        if (!card || !details || !dialogTitle || !dialogContent) return;
        if (movedDetails) restoreDetails();
        opener = button;
        dialogTitle.textContent = card.querySelector('h2')?.textContent ?? 'Medium bearbeiten';
        detailsPlaceholder = document.createComment('media-details');
        details.parentNode?.insertBefore(detailsPlaceholder, details);
        details.open = true;
        movedDetails = details;
        dialogContent.append(details);
        catalogDialog.showModal();
        closeButton?.focus();
      });
    });
    closeButton?.addEventListener('click', () => catalogDialog.close());
    catalogDialog.addEventListener('click', (event) => {
      if (event.target === catalogDialog) catalogDialog.close();
    });
    catalogDialog.addEventListener('close', restoreDetails);
    const selectedCard = document.querySelector('[data-media-selected="true"]');
    selectedCard?.querySelector('[data-media-dialog-open]')?.click();
  }
})();


/* Keep the theme fallback visible if a media file disappears or fails verification. */
document.querySelectorAll('.cms-content-thumb img').forEach((image) => {
    image.addEventListener('error', () => { image.hidden = true; });
    if (image.complete && image.naturalWidth === 0) image.hidden = true;
});
