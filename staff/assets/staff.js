// HLTS staff app: phone menu, confirmations, name filters and live chat.
(function () {
  'use strict';

  // ---- Phone menu ----
  var toggles = document.querySelectorAll('[data-menu]');
  if (toggles.length) {
    var setOpen = function (open) {
      document.body.classList.toggle('menu-open', open);
      toggles.forEach(function (t) { t.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    };
    toggles.forEach(function (toggle) {
      toggle.addEventListener('click', function (e) {
        e.stopPropagation();
        setOpen(!document.body.classList.contains('menu-open'));
      });
    });
    // Tap outside the menu, or press Escape, to close it.
    document.addEventListener('click', function (e) {
      var side = document.getElementById('side');
      if (document.body.classList.contains('menu-open') && side && !side.contains(e.target)) setOpen(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') setOpen(false);
    });
  }
  // ---- "Are you sure?" on forms and buttons marked data-confirm ----
  document.addEventListener('submit', function (e) {
    var form = e.target;
    var button = e.submitter;
    var message = (button && button.getAttribute('data-confirm')) || form.getAttribute('data-confirm');
    if (message && !window.confirm(message)) e.preventDefault();
  });

  // ---- Filter a list of names as you type ----
  Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (input) {
    var list = document.getElementById(input.getAttribute('data-filter'));
    if (!list) return;
    input.addEventListener('input', function () {
      var q = input.value.trim().toLowerCase();
      Array.prototype.forEach.call(list.querySelectorAll('[data-name]'), function (row) {
        row.hidden = q !== '' && row.getAttribute('data-name').indexOf(q) === -1;
      });
    });
  });

  // ---- Pop-ups (New message, New group, Forward) ----
  var openDialog = function (dlg) {
    if (!dlg) return false;
    if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    var first = dlg.querySelector('input[type=search], input:not([type=hidden])');
    if (first) first.focus();
    return true;
  };
  document.addEventListener('click', function (e) {
    var opener = e.target.closest && e.target.closest('[data-dialog]');
    if (opener && openDialog(document.getElementById(opener.getAttribute('data-dialog')))) e.preventDefault();
    var closer = e.target.closest && e.target.closest('[data-close]');
    if (closer) { var d = closer.closest('dialog'); if (d) d.close(); }
    // Tapping the dimmed area around a pop-up closes it.
    if (e.target.tagName === 'DIALOG') {
      var r = e.target.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) e.target.close();
    }
  });

  // ---- Tables on small screens: key columns stay, "⋯" opens the rest ----
  Array.prototype.forEach.call(document.querySelectorAll('table.table'), function (table) {
    var heads = Array.prototype.slice.call(table.querySelectorAll('thead th'));
    var optional = heads.map(function (th) { return th.classList.contains('opt'); });
    if (optional.indexOf(true) === -1) return;
    var th = document.createElement('th');
    th.className = 'more-col';
    th.appendChild(Object.assign(document.createElement('span'), { className: 'visually-hidden', textContent: 'More' }));
    table.querySelector('thead tr').appendChild(th);
    Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (tr) {
      var cells = Array.prototype.slice.call(tr.children);
      cells.forEach(function (td, i) { if (optional[i]) td.classList.add('opt'); });
      var td = document.createElement('td');
      td.className = 'more-col';
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'icon-btn';
      b.textContent = '⋯';
      var title = (cells[0].querySelector('a, strong') || cells[0]).textContent.trim();
      b.setAttribute('aria-label', 'More about ' + title);
      b.addEventListener('click', function () { openRowSheet(title, cells.filter(function (c, i) { return optional[i]; }), heads); });
      td.appendChild(b);
      tr.appendChild(td);
    });
  });
  // The panel borrows the row's own cells (so buttons and forms inside still work) and gives them back on close.
  var openRowSheet = function (title, cells) {
    var dlg = document.createElement('dialog');
    dlg.className = 'modal sheet';
    var head = document.createElement('div');
    head.className = 'modal-head';
    head.appendChild(Object.assign(document.createElement('h2'), { textContent: title }));
    var x = Object.assign(document.createElement('button'), { type: 'button', className: 'icon-btn', textContent: '×' });
    x.setAttribute('aria-label', 'Close');
    x.setAttribute('data-close', '');
    head.appendChild(x);
    dlg.appendChild(head);
    var list = document.createElement('dl');
    list.className = 'facts';
    var moved = [];
    cells.forEach(function (td) {
      var label = td.getAttribute('data-label');
      var wrap = document.createElement('div');
      if (label) wrap.appendChild(Object.assign(document.createElement('dt'), { textContent: label }));
      var dd = document.createElement('dd');
      while (td.firstChild) dd.appendChild(td.firstChild);
      moved.push([td, dd]);
      wrap.appendChild(dd);
      list.appendChild(wrap);
    });
    dlg.appendChild(list);
    dlg.addEventListener('close', function () {
      moved.forEach(function (pair) { while (pair[1].firstChild) pair[0].appendChild(pair[1].firstChild); });
      dlg.remove();
    });
    document.body.appendChild(dlg);
    openDialog(dlg);
  };

  // ---- Profile photo: shrink to a 320px square in the browser, then upload ----
  Array.prototype.forEach.call(document.querySelectorAll('[data-photo-form]'), function (form) {
    var input = form.querySelector('input[type=file]');
    input.addEventListener('change', function () {
      var file = input.files[0];
      if (!file) return;
      var send = function () { form.submit(); };
      if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap || !window.DataTransfer) {
        if (file.size > 1000000) { window.alert('That photo is too large. Please choose a smaller one.'); input.value = ''; return; }
        send();
        return;
      }
      createImageBitmap(file).then(function (bmp) {
        var side = Math.min(bmp.width, bmp.height);
        var canvas = document.createElement('canvas');
        canvas.width = canvas.height = 320;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, 320, 320);
        ctx.drawImage(bmp, (bmp.width - side) / 2, (bmp.height - side) / 2, side, side, 0, 0, 320, 320);
        canvas.toBlob(function (blob) {
          if (!blob) { send(); return; }
          var dt = new DataTransfer();
          dt.items.add(new File([blob], 'photo.jpg', { type: 'image/jpeg' }));
          input.files = dt.files;
          send();
        }, 'image/jpeg', 0.85);
      }).catch(function () { window.alert('That photo couldn’t be read. Please use a JPG, PNG or WebP photo.'); input.value = ''; });
    });
  });

  // ---- Chat ----
  var thread = document.getElementById('thread');
  if (thread) {
    var conv = thread.getAttribute('data-conversation');
    var isGroup = thread.getAttribute('data-group') === '1';
    var isMember = thread.getAttribute('data-member') === '1';
    var token = thread.getAttribute('data-csrf');
    var last = 0, first = 0, delivered = 0, read = 0;
    var byId = {};
    var selected = {};
    var selecting = false;
    var touch = 'ontouchstart' in window;
    var scrollDown = function () { window.scrollTo(0, document.body.scrollHeight); };
    var size = function (b) { return b >= 1000000 ? (Math.round(b / 100000) / 10) + ' MB' : Math.max(1, Math.round(b / 1000)) + ' KB'; };
    var el = function (tag, cls, text) {
      var n = document.createElement(tag);
      if (cls) n.className = cls;
      if (text != null) n.textContent = text;
      return n;
    };
    var postForm = function (url, fields) {
      var fd = new FormData();
      fd.append('_csrf', token);
      Object.keys(fields).forEach(function (k) {
        [].concat(fields[k]).forEach(function (v) { fd.append(k, v); });
      });
      return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { if (!r.ok || d.error) throw new Error(d.error || 'That didn’t work. Try again.'); return d; }); });
    };
    var toast = function (text) {
      var t = el('div', 'toast', text);
      t.setAttribute('role', 'status');
      document.body.appendChild(t);
      setTimeout(function () { t.remove(); }, 2600);
    };

    var avatar = function (name, url) {
      var a = el('span', 'avatar small' + (url ? ' has-photo' : ''));
      a.setAttribute('aria-hidden', 'true');
      if (url) {
        var img = el('img');
        img.src = url;
        img.alt = '';
        img.loading = 'lazy';
        a.appendChild(img);
      } else {
        a.textContent = name.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || '?';
      }
      return a;
    };
    var ticks = function (m) {
      var state = m.id <= read ? 'read' : (m.id <= delivered ? 'delivered' : 'sent');
      var span = el('span', 'ticks ' + state, state === 'sent' ? '✓' : '✓✓');
      span.setAttribute('aria-label', state === 'read' ? 'Read' : state === 'delivered' ? 'Delivered' : 'Sent');
      span.title = span.getAttribute('aria-label');
      return span;
    };
    var updateTicks = function () {
      Array.prototype.forEach.call(thread.querySelectorAll('.msg.mine'), function (node) {
        var m = byId[node.getAttribute('data-id')];
        var old = node.querySelector('.ticks');
        if (m && old && !m.deleted) old.replaceWith(ticks(m));
      });
    };

    var build = function (m) {
      var node;
      if (m.system) {
        node = el('p', 'sys', m.body);
      } else {
        node = el('div', 'msg' + (m.mine ? ' mine' : '') + (m.deleted ? ' gone' : ''));
        node.setAttribute('data-id', m.id);
        if (isGroup && !m.mine) node.appendChild(avatar(m.sender || '', m.photo));
        var bubble = el('div', 'bubble');
        if (isGroup && !m.mine) bubble.appendChild(el('span', 'who', m.sender));
        if (m.deleted) {
          var d = el('p', 'muted'); d.appendChild(el('em', null, 'Message deleted')); bubble.appendChild(d);
        } else {
          if (m.forwarded) bubble.appendChild(el('span', 'fwd', 'Forwarded'));
          if (m.reply) {
            var q = el('a', 'quote');
            q.href = '#m' + m.reply.id;
            q.appendChild(el('span', 'who', m.reply.sender || ''));
            q.appendChild(el('span', null, m.reply.text));
            bubble.appendChild(q);
          }
          if (m.body) bubble.appendChild(el('p', 'text', m.body));
          m.files.forEach(function (f) {
            var a = el('a', 'file', f.name + ' ');
            a.href = '/messages/file/' + f.id;
            a.setAttribute('download', '');
            a.appendChild(el('span', 'muted small', size(f.size)));
            bubble.appendChild(a);
          });
        }
        var meta = el('span', 'time', m.time + ' ');
        if (m.mine && !m.deleted) meta.appendChild(ticks(m));
        bubble.appendChild(meta);
        node.appendChild(bubble);
        if (isMember && !m.deleted) {
          var more = el('button', 'more-btn', '⋯');
          more.type = 'button';
          more.setAttribute('aria-label', 'Message options');
          node.appendChild(more);
          if (m.mine) {
            var del = el('button', 'swipe-delete', 'Delete');
            del.type = 'button';
            node.appendChild(del);
          }
        }
      }
      node.id = 'm' + m.id;
      return node;
    };
    var render = function (m, prepend) {
      byId[m.id] = m;
      var existing = document.getElementById('m' + m.id);
      var node = build(m);
      if (existing) { existing.replaceWith(node); return; }
      var empty = thread.querySelector('.empty-note');
      if (empty) empty.remove();
      if (prepend) {
        var anchor = thread.querySelector('.msg, .sys');
        thread.insertBefore(node, anchor);
      } else {
        thread.appendChild(node);
      }
    };

    var olderBtn = null;
    var showOlder = function (more) {
      if (olderBtn) { olderBtn.remove(); olderBtn = null; }
      if (!more) return;
      olderBtn = el('button', 'link older', 'Show earlier messages');
      olderBtn.type = 'button';
      olderBtn.addEventListener('click', function () {
        var h = document.body.scrollHeight;
        fetch('/messages/' + conv + '/poll?before=' + first, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            data.messages.slice().reverse().forEach(function (m) { render(m, true); first = Math.min(first, m.id); });
            showOlder(data.more);
            window.scrollTo(0, document.body.scrollHeight - h);
          });
      });
      thread.insertBefore(olderBtn, thread.firstChild);
    };

    var busy = false;
    var apply = function (data) {
      delivered = data.delivered || 0;
      read = data.read || 0;
      (data.messages || []).forEach(function (m) {
        render(m);
        last = Math.max(last, m.id);
        first = first ? Math.min(first, m.id) : m.id;
      });
      updateTicks();
    };
    var poll = function () {
      if (busy || document.hidden) return;
      busy = true;
      fetch('/messages/' + conv + '/poll?after=' + last, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (!data) return;
          var nearBottom = window.innerHeight + window.scrollY >= document.body.scrollHeight - 200;
          var count = (data.messages || []).length;
          apply(data);
          if (count && nearBottom) scrollDown();
        })
        .catch(function () {})
        .then(function () { busy = false; });
    };
    // First load: replace the plain page with the live version.
    fetch('/messages/' + conv + '/poll?latest=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        thread.textContent = '';
        if (!data.messages.length) thread.appendChild(el('p', 'muted center empty-note', 'No messages yet. Say hello.'));
        apply(data);
        showOlder(data.more);
        if (location.hash && document.getElementById(location.hash.slice(1))) {
          document.getElementById(location.hash.slice(1)).scrollIntoView({ block: 'center' });
        } else {
          scrollDown();
        }
      })
      .catch(function () {});
    setInterval(poll, 4000);
    document.addEventListener('visibilitychange', poll);

    // ---- Reply ----
    var composer = document.getElementById('composer');
    var replyBar = document.getElementById('reply-bar');
    var setReply = function (m) {
      if (!composer || !m) return;
      composer.reply_to.value = m.id;
      replyBar.querySelector('[data-reply-who]').textContent = m.mine ? 'You' : m.sender;
      replyBar.querySelector('[data-reply-text]').textContent = m.body ? m.body.slice(0, 120) : (m.files.length ? 'Document' : '');
      replyBar.hidden = false;
      composer.querySelector('textarea').focus();
    };
    var clearReply = function () {
      if (!composer) return;
      composer.reply_to.value = '';
      replyBar.hidden = true;
    };
    if (replyBar) replyBar.querySelector('[data-reply-cancel]').addEventListener('click', clearReply);

    // ---- Selecting messages (press and hold, or "Select" in the menu) ----
    var bar = document.getElementById('select-bar');
    var selectedIds = function () { return Object.keys(selected).map(Number).sort(function (a, b) { return a - b; }); };
    var refreshBar = function () {
      var ids = selectedIds();
      if (!ids.length) { stopSelecting(); return; }
      bar.querySelector('[data-count]').textContent = ids.length;
      var allMine = ids.every(function (id) { return byId[id] && byId[id].mine; });
      var del = bar.querySelector('[data-act=delete]');
      var rep = bar.querySelector('[data-act=reply]');
      if (del) del.hidden = !allMine;
      if (rep) rep.hidden = ids.length !== 1;
    };
    var toggle = function (node) {
      var id = node.getAttribute('data-id');
      if (!id || !byId[id] || byId[id].deleted) return;
      if (selected[id]) { delete selected[id]; node.classList.remove('selected'); } else { selected[id] = true; node.classList.add('selected'); }
      refreshBar();
    };
    var startSelecting = function (node) {
      selecting = true;
      document.body.classList.add('selecting');
      bar.hidden = false;
      if (navigator.vibrate) navigator.vibrate(15);
      toggle(node);
    };
    var stopSelecting = function () {
      selecting = false;
      selected = {};
      document.body.classList.remove('selecting');
      bar.hidden = true;
      Array.prototype.forEach.call(thread.querySelectorAll('.msg.selected'), function (n) { n.classList.remove('selected'); });
    };

    var deleteIds = function (ids) {
      if (!ids.length || !window.confirm(ids.length === 1 ? 'Delete this message for everyone?' : 'Delete ' + ids.length + ' messages for everyone?')) return;
      postForm('/messages/delete', { 'ids[]': ids })
        .then(function () {
          ids.forEach(function (id) { var m = byId[id]; if (m) { m.deleted = true; m.body = null; m.files = []; render(m); } });
          stopSelecting();
        })
        .catch(function (err) { window.alert(err.message); });
    };
    var forwardIds = [];
    var forward = function (ids) {
      forwardIds = ids;
      var dlg = document.getElementById('dlg-forward');
      if (!dlg) return;
      Array.prototype.forEach.call(dlg.querySelectorAll('input[type=checkbox]'), function (c) { c.checked = false; });
      openDialog(dlg);
    };
    var forwardForm = document.getElementById('forward-form');
    if (forwardForm) {
      forwardForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var conversations = [], users = [];
        Array.prototype.forEach.call(forwardForm.querySelectorAll('input:checked'), function (c) { (c.name === 'users[]' ? users : conversations).push(c.value); });
        postForm('/messages/forward', { 'ids[]': forwardIds, 'conversations[]': conversations, 'users[]': users })
          .then(function (d) {
            document.getElementById('dlg-forward').close();
            stopSelecting();
            toast('Forwarded to ' + d.count + (d.count === 1 ? ' chat' : ' chats'));
            poll();
          })
          .catch(function (err) { window.alert(err.message); });
      });
    }
    if (bar) {
      bar.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b) return;
        var ids = selectedIds();
        var act = b.getAttribute('data-act');
        if (act === 'cancel') stopSelecting();
        if (act === 'reply' && ids.length === 1) { setReply(byId[ids[0]]); stopSelecting(); }
        if (act === 'forward') forward(ids);
        if (act === 'delete') deleteIds(ids);
        if (act === 'copy') {
          var text = ids.map(function (id) { return byId[id].body || ''; }).filter(Boolean).join('\n\n');
          if (navigator.clipboard) navigator.clipboard.writeText(text).then(function () { toast('Copied'); stopSelecting(); });
        }
      });
    }

    // ---- Menu on each message (the ⋯ button, mainly for computers) ----
    var menu = null;
    var closeMenu = function () { if (menu) { menu.remove(); menu = null; } };
    var openMenu = function (node, button) {
      closeMenu();
      var m = byId[node.getAttribute('data-id')];
      menu = el('div', 'msg-menu');
      menu.setAttribute('role', 'menu');
      var item = function (label, fn, cls) {
        var b = el('button', cls || '', label);
        b.type = 'button';
        b.setAttribute('role', 'menuitem');
        b.addEventListener('click', function (e) { e.stopPropagation(); closeMenu(); fn(); });
        menu.appendChild(b);
      };
      item('Reply', function () { setReply(m); });
      item('Forward', function () { forward([m.id]); });
      item('Select', function () { startSelecting(node); });
      if (m.body && navigator.clipboard) item('Copy', function () { navigator.clipboard.writeText(m.body).then(function () { toast('Copied'); }); });
      if (m.mine) item('Delete', function () { deleteIds([m.id]); }, 'danger');
      document.body.appendChild(menu);
      var r = button.getBoundingClientRect();
      var top = r.bottom + window.scrollY + 4;
      if (r.bottom + menu.offsetHeight > window.innerHeight - 10) top = r.top + window.scrollY - menu.offsetHeight - 4;
      menu.style.top = top + 'px';
      menu.style.left = Math.max(8, Math.min(window.innerWidth - menu.offsetWidth - 8, r.left + window.scrollX - menu.offsetWidth + r.width)) + 'px';
      menu.querySelector('button').focus();
    };

    // ---- Taps, swipes and press-and-hold ----
    var revealed = null;
    var hide = function () { if (revealed) { revealed.classList.remove('show-delete'); revealed = null; } };
    var ignoreClick = false;
    thread.addEventListener('click', function (e) {
      // The tap that ends a press-and-hold isn't a second tap.
      if (ignoreClick && ignoreClick.contains(e.target)) { ignoreClick = null; e.preventDefault(); return; }
      var node = e.target.closest('.msg');
      if (e.target.closest('.swipe-delete')) { e.preventDefault(); hide(); deleteIds([Number(node.getAttribute('data-id'))]); return; }
      if (e.target.closest('.more-btn')) { e.preventDefault(); e.stopPropagation(); openMenu(node, e.target.closest('.more-btn')); return; }
      if (selecting && node) { e.preventDefault(); toggle(node); return; }
      var quote = e.target.closest('.quote');
      if (quote) {
        var target = document.getElementById(quote.getAttribute('href').slice(1));
        if (target) { e.preventDefault(); target.scrollIntoView({ behavior: 'smooth', block: 'center' }); target.classList.add('flash'); setTimeout(function () { target.classList.remove('flash'); }, 1200); }
      }
      if (revealed && !e.target.closest('.show-delete')) hide();
    });
    document.addEventListener('click', function (e) { if (menu && !menu.contains(e.target)) closeMenu(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeMenu(); if (selecting) stopSelecting(); } });

    var press = null;
    thread.addEventListener('pointerdown', function (e) {
      var node = e.target.closest('.msg');
      if (!node || !isMember || e.target.closest('a, button') || e.button > 0) return;
      press = { node: node, x: e.clientX, y: e.clientY, dx: 0, swiping: false, touch: e.pointerType !== 'mouse' };
      press.timer = setTimeout(function () {
        if (press && !press.swiping) {
          press.held = true;
          if (selecting) { toggle(node); } else { startSelecting(node); }
        }
      }, 450);
    });
    thread.addEventListener('pointermove', function (e) {
      if (!press) return;
      var dx = e.clientX - press.x, dy = e.clientY - press.y;
      if (Math.abs(dx) > 8 || Math.abs(dy) > 8) clearTimeout(press.timer);
      if (!press.touch || selecting) return;
      if (!press.swiping && Math.abs(dy) > Math.abs(dx)) { press = null; return; }
      if (Math.abs(dx) > 10) {
        press.swiping = true;
        press.dx = Math.max(-90, Math.min(90, dx));
        press.node.querySelector('.bubble').style.transform = 'translateX(' + press.dx + 'px)';
      }
    });
    var endPress = function () {
      if (!press) return;
      clearTimeout(press.timer);
      var p = press;
      press = null;
      if (p.held) {
        ignoreClick = p.node;
        setTimeout(function () { ignoreClick = null; }, 500);
      }
      var bubble = p.node.querySelector('.bubble');
      if (bubble) bubble.style.transform = '';
      if (!p.swiping) return;
      var m = byId[p.node.getAttribute('data-id')];
      if (p.dx > 60 && m && !m.deleted) {
        if (navigator.vibrate) navigator.vibrate(10);
        setReply(m);
      } else if (p.dx < -60 && m && m.mine && !m.deleted) {
        hide();
        p.node.classList.add('show-delete');
        revealed = p.node;
      }
    };
    thread.addEventListener('pointerup', endPress);
    thread.addEventListener('pointercancel', endPress);
    // Don't open the phone's own menu when holding a message.
    thread.addEventListener('contextmenu', function (e) { if (e.target.closest('.msg') && touch) e.preventDefault(); });

    // ---- Sending ----
    if (composer && window.FormData && window.fetch) {
      var text = composer.querySelector('textarea');
      var fileInput = composer.querySelector('input[type=file]');
      var fileName = composer.querySelector('[data-file-name]');
      fileInput.addEventListener('change', function () {
        fileName.textContent = fileInput.files.length ? fileInput.files[0].name : '';
      });
      text.addEventListener('keydown', function (e) {
        // Enter sends on computers; Shift+Enter makes a new line. Phones keep Enter for new lines.
        if (e.key === 'Enter' && !e.shiftKey && !touch) {
          e.preventDefault();
          composer.requestSubmit();
        }
      });
      composer.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!text.value.trim() && !fileInput.files.length) return;
        var button = composer.querySelector('button[type=submit]');
        button.disabled = true;
        fetch(composer.action, { method: 'POST', body: new FormData(composer), credentials: 'same-origin', headers: { Accept: 'application/json' } })
          .then(function (r) {
            if (r.status === 413) throw new Error('That file is too big.');
            return r.json().then(function (data) {
              if (!r.ok || data.error) throw new Error(data.error || 'Not sent. Try again.');
            });
          })
          .then(function () {
            text.value = '';
            fileInput.value = '';
            fileName.textContent = '';
            clearReply();
            busy = false;
            poll();
            setTimeout(scrollDown, 300);
          })
          .catch(function (err) { window.alert(err.message || 'Not sent. Try again.'); })
          .then(function () { button.disabled = false; text.focus(); });
      });
    }
  }

  // ---- Unread count in the menu (this check also tells senders it was delivered) ----
  if (document.body.classList.contains('app') && !thread) {
    setInterval(function () {
      if (document.hidden) return;
      fetch('/messages/unread', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (!data) return;
          document.querySelectorAll('.side a[href="/messages"], .bottom-bar a[href="/messages"]').forEach(function (link) {
            var badge = link.querySelector('[data-unread]');
            if (data.unread > 0) {
              if (!badge) { badge = el2('b', 'badge'); badge.setAttribute('data-unread', ''); link.appendChild(badge); }
              badge.textContent = data.unread > 99 ? '99+' : String(data.unread);
            } else if (badge) {
              badge.remove();
            }
          });
        })
        .catch(function () {});
    }, 60000);
  }

  // ---- Folded sub-tabs on phones: tap elsewhere to close ----
  document.addEventListener('click', function (e) {
    document.querySelectorAll('details.subnav-pick[open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });

  // ---- Accounts: dropdowns that refresh the page, and running totals on journals ----
  document.querySelectorAll('[data-autosubmit]').forEach(function (sel) {
    sel.addEventListener('change', function () { if (sel.form) sel.form.submit(); });
  });
  function toKobo(text) {
    var t = String(text || '').replace(/[₦,\s]/g, '');
    var neg = /^\(.*\)$/.test(t);
    t = t.replace(/[()]/g, '');
    if (!/^\d*(\.\d{0,2})?$/.test(t) || t === '' || t === '.') return t === '' ? 0 : NaN;
    var k = Math.round(parseFloat(t) * 100);
    return neg ? -k : k;
  }
  function fmtKobo(k) {
    return (k / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  document.querySelectorAll('[data-journal], [data-opening]').forEach(function (form) {
    var body = form.querySelector('[data-lines]') || form.querySelector('tbody');
    var dOut = form.querySelector('[data-total=debit]');
    var cOut = form.querySelector('[data-total=credit]');
    var note = form.querySelector('[data-balance-note]');
    var opening = form.hasAttribute('data-opening');
    function sum() {
      var d = 0, c = 0, bad = false;
      form.querySelectorAll('input[name^="debit"]').forEach(function (i) { var k = toKobo(i.value); if (isNaN(k)) bad = true; else d += k; });
      form.querySelectorAll('input[name^="credit"]').forEach(function (i) { var k = toKobo(i.value); if (isNaN(k)) bad = true; else c += k; });
      dOut.textContent = fmtKobo(d);
      cOut.textContent = fmtKobo(c);
      if (!note) return;
      note.classList.remove('alert');
      if (bad) { note.textContent = 'Some amounts aren’t numbers.'; note.classList.add('alert'); }
      else if (d === c) { note.textContent = d ? 'Balanced.' : ''; }
      else if (opening) { note.textContent = 'Difference of ' + fmtKobo(Math.abs(d - c)) + ' will go to Opening balance equity.'; }
      else { note.textContent = 'Out by ' + fmtKobo(Math.abs(d - c)) + '.'; note.classList.add('alert'); }
    }
    form.addEventListener('input', function (e) {
      var t = e.target;
      // Typing in one side clears the other on the same line.
      if (t.name && /^(debit|credit)/.test(t.name) && t.value !== '') {
        var other = t.closest('tr').querySelector('input[name^="' + (t.name.indexOf('debit') === 0 ? 'credit' : 'debit') + '"]');
        if (other && other.value !== '') other.value = '';
      }
      sum();
    });
    var add = form.querySelector('[data-add-line]');
    if (add) add.addEventListener('click', function () {
      var rows = body.querySelectorAll('tr');
      if (rows.length >= 60) return;
      var copy = rows[rows.length - 1].cloneNode(true);
      copy.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      copy.querySelector('select').selectedIndex = 0;
      body.appendChild(copy);
      copy.querySelector('select').focus();
    });
    body.addEventListener('click', function (e) {
      var b = e.target.closest('[data-remove-line]');
      if (!b) return;
      var rows = body.querySelectorAll('tr');
      var row = b.closest('tr');
      if (rows.length > 2) row.remove();
      else { row.querySelectorAll('input').forEach(function (i) { i.value = ''; }); row.querySelector('select').selectedIndex = 0; }
      sum();
    });
    sum();
  });
  function el2(tag, cls) { var n = document.createElement(tag); n.className = cls; return n; }
})();

// ---- Finance: invoice line totals, and copying a pay link ----
(function () {
  function toKobo(text) {
    var t = String(text || '').replace(/[₦,\s]/g, '');
    if (t === '') return 0;
    if (!/^\d*(\.\d{0,2})?$/.test(t) || t === '.') return NaN;
    return Math.round(parseFloat(t) * 100);
  }
  function fmt(k) { return (k / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  document.querySelectorAll('[data-invoice]').forEach(function (form) {
    var body = form.querySelector('[data-lines]');
    var rate = parseFloat(form.getAttribute('data-vat-rate') || '0');
    var vatBox = form.querySelector('input[name=vat]');
    function sum() {
      var sub = 0;
      body.querySelectorAll('tr').forEach(function (tr) {
        var q = parseInt(tr.querySelector('input[name^=quantity]').value || '1', 10);
        var u = toKobo(tr.querySelector('input[name^=unit]').value);
        var amt = isNaN(u) || isNaN(q) ? 0 : u * q;
        tr.querySelector('[data-line-amount]').textContent = isNaN(u) ? '?' : fmt(amt);
        sub += amt;
      });
      var vat = vatBox && vatBox.checked ? Math.round(sub * rate / 100) : 0;
      form.querySelector('[data-sub]').textContent = fmt(sub);
      form.querySelector('[data-vat]').textContent = fmt(vat);
      form.querySelector('[data-grand]').textContent = fmt(sub + vat);
    }
    form.addEventListener('input', sum);
    form.addEventListener('change', sum);
    form.querySelector('[data-add-line]').addEventListener('click', function () {
      var rows = body.querySelectorAll('tr');
      if (rows.length >= 30) return;
      var copy = rows[rows.length - 1].cloneNode(true);
      copy.querySelectorAll('input').forEach(function (i) { i.value = i.name.indexOf('quantity') === 0 ? '1' : ''; });
      body.appendChild(copy);
      copy.querySelector('input').focus();
      sum();
    });
    body.addEventListener('click', function (e) {
      var b = e.target.closest('[data-remove-line]');
      if (!b) return;
      var rows = body.querySelectorAll('tr');
      var row = b.closest('tr');
      if (rows.length > 1) row.remove();
      else row.querySelectorAll('input').forEach(function (i) { i.value = i.name.indexOf('quantity') === 0 ? '1' : ''; });
      sum();
    });
    sum();
  });
  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var src = btn.closest('div').querySelector('[data-copy-source]');
      if (!src) return;
      var done = function () { var t = btn.textContent; btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = t; }, 1600); };
      if (navigator.clipboard) navigator.clipboard.writeText(src.value).then(done, function () { src.select(); });
      else { src.select(); document.execCommand('copy'); done(); }
    });
  });
  // ---- Clock-in with location: read the phone's position, then send the form ----
  document.querySelectorAll('form[data-clock-location]').forEach(function (form) {
    var hint = form.querySelector('.clock-hint');
    var button = form.querySelector('button[type="submit"]');
    var sending = false;
    form.addEventListener('submit', function (e) {
      if (sending) return;
      e.preventDefault();
      if (!navigator.geolocation) {
        if (hint) hint.textContent = 'This browser can’t share your location. Open the app in Chrome or Safari.';
        return;
      }
      if (button) button.disabled = true;
      if (hint) hint.textContent = 'Finding where you are…';
      navigator.geolocation.getCurrentPosition(function (pos) {
        form.elements.lat.value = pos.coords.latitude;
        form.elements.lng.value = pos.coords.longitude;
        form.elements.accuracy.value = pos.coords.accuracy;
        sending = true;
        form.submit();
      }, function (err) {
        if (button) button.disabled = false;
        if (!hint) return;
        hint.textContent = err.code === 1
          ? 'Location is blocked. Allow location for this site in your browser settings (and turn on Location on your phone), then try again.'
          : 'Your phone couldn’t find where you are. Step outside or near a window, then try again.';
      }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    });
  });
})();

// Copy-link boxes: select the whole link on focus.
document.addEventListener('focusin', function (e) {
  if (e.target.matches && e.target.matches('input.copy-link')) { e.target.select(); }
});
