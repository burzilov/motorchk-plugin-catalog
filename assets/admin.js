(function () {
  if (window.__catalogAdminBound) return;
  window.__catalogAdminBound = true;

  function csrf(el) {
    return el.getAttribute('data-csrf') || '';
  }

  // Окно подтверждения ядра (motorchk >= 0.8.10); на старом ядре — браузерный confirm()
  function ask(o) {
    if (window.Motorchk && typeof window.Motorchk.confirm === 'function') {
      return window.Motorchk.confirm(o);
    }
    return Promise.resolve(window.confirm([o.title, o.message].filter(Boolean).join('\n\n')));
  }

  function notify(message, type) {
    var t = window.Motorchk && window.Motorchk.toast;
    if (t && typeof t.show === 'function') {
      t.show(message, type || 'success');
    } else if (type === 'error') {
      window.alert(message);
    }
  }

  function postForm(url, data, token) {
    var body = new FormData();
    Object.keys(data).forEach(function (k) {
      if (Array.isArray(data[k])) {
        data[k].forEach(function (v) { body.append(k + '[]', v); });
      } else {
        body.append(k, data[k]);
      }
    });
    body.append('_csrf', token);
    return fetch(url, {
      method: 'POST',
      body: body,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-Token': token },
    }).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok || j.ok === false) {
          throw new Error(j.error || r.statusText || 'Ошибка');
        }
        return j;
      });
    });
  }

  function selection(root) {
    if (!root.__selected) root.__selected = [];
    return root.__selected;
  }

  function updateBulk(root) {
    var picked = selection(root);
    var n = picked.length;
    var count = root.querySelector('[data-catalog-count]');
    var del = root.querySelector('[data-catalog-delete-selected]');
    var clear = root.querySelector('[data-catalog-clear]');
    var bulk = root.querySelector('[data-catalog-bulk]');
    if (count) count.textContent = 'Выбрано: ' + n;
    if (del) {
      del.textContent = 'Удалить выбранные (' + n + ')';
      del.disabled = n === 0;
    }
    if (clear) clear.disabled = n === 0;
    if (bulk) bulk.hidden = root.querySelectorAll('[data-catalog-list] [data-path]').length === 0;
    root.querySelectorAll('[data-catalog-list] [data-path]').forEach(function (li) {
      var on = picked.indexOf(li.getAttribute('data-path')) !== -1;
      li.classList.toggle('is-selected', on);
      var box = li.querySelector('[data-catalog-pick]');
      if (box) box.checked = on;
    });
  }

  function renderGallery(root, images) {
    var list = root.querySelector('[data-catalog-list]');
    if (!list) return;
    var paths = (images || []).map(function (item) { return item.path; });
    root.__selected = selection(root).filter(function (p) { return paths.indexOf(p) !== -1; });
    list.innerHTML = '';
    (images || []).forEach(function (item, i) {
      var li = document.createElement('li');
      li.className = 'cat-gallery__item' + (i === 0 ? ' is-primary' : '');
      li.draggable = true;
      li.setAttribute('data-path', item.path);
      var img = document.createElement('img');
      img.src = item.thumb_url;
      img.alt = '';
      img.width = 96;
      img.height = 96;
      img.loading = 'lazy';
      img.draggable = false;
      var label = document.createElement('label');
      label.className = 'cat-gallery__pick';
      label.title = 'Выбрать';
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.setAttribute('data-catalog-pick', '');
      box.setAttribute('aria-label', 'Выбрать фото ' + (i + 1));
      label.appendChild(box);
      li.appendChild(img);
      li.appendChild(label);
      list.appendChild(li);
    });
    var empty = root.querySelector('[data-catalog-empty]');
    if (empty) empty.hidden = (images || []).length > 0;
    updateBulk(root);
  }

  function galleryOrder(root) {
    return Array.prototype.map.call(root.querySelectorAll('[data-catalog-list] [data-path]'), function (el) {
      return el.getAttribute('data-path');
    });
  }

  function togglePick(root, path, on) {
    var picked = selection(root);
    var at = picked.indexOf(path);
    if (on && at === -1) picked.push(path);
    if (!on && at !== -1) picked.splice(at, 1);
    updateBulk(root);
  }

  function bindGallery(root) {
    if (root.__bound) return;
    root.__bound = true;
    var status = root.querySelector('[data-catalog-status]');
    var setStatus = function (t) {
      if (status) status.textContent = t || '';
    };
    var busy = false;

    root.addEventListener('change', function (ev) {
      var pick = ev.target.closest('[data-catalog-pick]');
      if (pick) {
        var li = pick.closest('[data-path]');
        if (li) togglePick(root, li.getAttribute('data-path'), pick.checked);
        return;
      }
      var input = ev.target.closest('[data-catalog-upload]');
      if (!input || !input.files || !input.files.length) return;
      var files = Array.prototype.slice.call(input.files);
      input.value = '';
      var chain = Promise.resolve();
      files.forEach(function (file) {
        chain = chain.then(function () {
          setStatus('Загрузка…');
          var body = new FormData();
          body.append('file', file);
          body.append('_csrf', csrf(root));
          return fetch(root.getAttribute('data-upload-url'), {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-Token': csrf(root) },
          })
            .then(function (r) {
              return r.json().then(function (j) {
                if (!r.ok || j.ok === false) throw new Error(j.error || 'Ошибка загрузки');
                renderGallery(root, j.images);
              });
            });
        });
      });
      chain.then(function () { setStatus('Готово'); }).catch(function (err) {
        setStatus(err.message || 'Ошибка');
      });
    });

    root.addEventListener('click', function (ev) {
      // клик по самой картинке — тоже выбор
      var img = ev.target.closest('.cat-gallery__item img');
      if (img) {
        var li = img.closest('[data-path]');
        var path = li.getAttribute('data-path');
        togglePick(root, path, selection(root).indexOf(path) === -1);
        return;
      }
      if (ev.target.closest('[data-catalog-clear]')) {
        root.__selected = [];
        updateBulk(root);
        return;
      }
      if (!ev.target.closest('[data-catalog-delete-selected]')) return;
      var paths = selection(root).slice();
      if (!paths.length || busy) return;
      var n = paths.length;
      ask({
        title: n === 1 ? 'Удалить фото?' : 'Удалить выбранные фото (' + n + ')?',
        message: 'Фото уберутся из галереи этой страницы. Файлы удалятся с диска, если больше нигде не используются; нужные другим страницам останутся.',
        confirmText: 'Удалить',
        danger: true,
      }).then(function (yes) {
        if (!yes) return;
        busy = true;
        setStatus('Удаление…');
        return postForm(root.getAttribute('data-delete-url'), { paths: paths }, csrf(root))
          .then(function (j) {
            root.__selected = [];
            renderGallery(root, j.images);
            var message = j.message || 'Удалено';
            setStatus(message);
            var keptAny = j.kept && Object.keys(j.kept).length > 0;
            notify(message, keptAny ? 'info' : 'success');
          })
          .catch(function (err) {
            setStatus(err.message);
            notify(err.message, 'error');
          })
          .then(function () { busy = false; });
      });
    });

    var dragEl = null;
    root.addEventListener('dragstart', function (ev) {
      var item = ev.target.closest('.cat-gallery__item');
      if (!item) return;
      dragEl = item;
      item.classList.add('is-dragging');
      ev.dataTransfer.effectAllowed = 'move';
      try { ev.dataTransfer.setData('text/plain', item.getAttribute('data-path')); } catch (e) { /* IE */ }
    });
    root.addEventListener('dragend', function () {
      if (dragEl) dragEl.classList.remove('is-dragging');
      dragEl = null;
    });
    root.addEventListener('dragover', function (ev) {
      if (!dragEl) return;
      ev.preventDefault();
      var item = ev.target.closest('.cat-gallery__item');
      var list = root.querySelector('[data-catalog-list]');
      if (!list) return;
      if (item && item !== dragEl) {
        var rect = item.getBoundingClientRect();
        var before = ev.clientX < rect.left + rect.width / 2;
        list.insertBefore(dragEl, before ? item : item.nextSibling);
      }
    });
    root.addEventListener('drop', function (ev) {
      if (!dragEl) return;
      ev.preventDefault();
      setStatus('Сохранение порядка…');
      postForm(
        root.getAttribute('data-reorder-url'),
        { order: JSON.stringify(galleryOrder(root)) },
        csrf(root)
      )
        .then(function (j) {
          renderGallery(root, j.images);
          setStatus('Порядок сохранён');
        })
        .catch(function (err) { setStatus(err.message); });
    });

    updateBulk(root);
  }

  function collectLayout(board) {
    var rows = [];
    board.querySelectorAll('.cat-board__row').forEach(function (row) {
      var slugs = Array.prototype.map.call(row.querySelectorAll('[data-slug]'), function (el) {
        return el.getAttribute('data-slug');
      });
      if (row.getAttribute('data-group') === 'new' && slugs.length === 0) return;
      rows.push(slugs);
    });
    return rows;
  }

  function bindBoard(board) {
    if (board.__bound) return;
    board.__bound = true;
    var dragCard = null;

    board.addEventListener('dragstart', function (ev) {
      var card = ev.target.closest('.cat-board__card');
      if (!card) return;
      dragCard = card;
      card.classList.add('is-dragging');
      ev.dataTransfer.effectAllowed = 'move';
    });
    board.addEventListener('dragend', function () {
      if (dragCard) dragCard.classList.remove('is-dragging');
      dragCard = null;
    });
    board.addEventListener('dragover', function (ev) {
      ev.preventDefault();
      if (!dragCard) return;
      var list = ev.target.closest('.cat-board__list');
      var card = ev.target.closest('.cat-board__card');
      if (!list) return;
      if (card && card !== dragCard) {
        var rect = card.getBoundingClientRect();
        var before = ev.clientX < rect.left + rect.width / 2;
        list.insertBefore(dragCard, before ? card : card.nextSibling);
      } else if (!card) {
        list.appendChild(dragCard);
      }
    });
    board.addEventListener('drop', function (ev) {
      ev.preventDefault();
      if (!dragCard) return;
      postForm(
        board.getAttribute('data-layout-url'),
        { layout: JSON.stringify(collectLayout(board)) },
        csrf(board)
      ).catch(function (err) {
        notify(err.message || 'Не удалось сохранить порядок', 'error');
      });
    });

    board.addEventListener('change', function (ev) {
      var box = ev.target.closest('[data-catalog-publish]');
      if (!box) return;
      var card = box.closest('[data-slug]');
      if (!card) return;
      postForm(
        board.getAttribute('data-publish-url'),
        { page: card.getAttribute('data-slug'), published: box.checked ? '1' : '' },
        csrf(board)
      ).catch(function (err) {
        box.checked = !box.checked;
        notify(err.message || 'Не удалось изменить публикацию', 'error');
      });
    });
  }

  function boot() {
    document.querySelectorAll('[data-catalog-gallery]').forEach(bindGallery);
    document.querySelectorAll('[data-catalog-board]').forEach(bindBoard);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
  document.body && document.body.addEventListener('htmx:afterSwap', boot);
})();
