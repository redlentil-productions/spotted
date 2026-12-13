// Opens images linked with data-lightbox in an overlay instead of following the link.
// Without JavaScript the links still go to the full image.
// The slideshow steps through the link's data-gallery list (JSON: [{src, caption, alt}]) when it has
// one, such as a cam's recent photos; otherwise through the links with the same data-lightbox value.
(function () {
  // Clicks are caught on the document, so links added later (the home page swaps in its
  // recent sightings when the filter changes) open here too.
  if (typeof HTMLDialogElement !== 'function') return;
  function allLinks() { return Array.prototype.slice.call(document.querySelectorAll('a[data-lightbox]')); }

  var box = document.createElement('dialog');
  box.className = 'lightbox';
  box.setAttribute('aria-label', 'Image viewer');
  box.innerHTML =
    '<figure><img alt=""><figcaption></figcaption></figure>' +
    '<button type="button" class="lb-close" aria-label="Close">&times;</button>' +
    '<button type="button" class="lb-prev" aria-label="Previous image">&lsaquo;</button>' +
    '<button type="button" class="lb-next" aria-label="Next image">&rsaquo;</button>';
  document.body.appendChild(box);

  var img = box.querySelector('img');
  var caption = box.querySelector('figcaption');
  var prev = box.querySelector('.lb-prev');
  var next = box.querySelector('.lb-next');
  var items = [];   // the open slideshow: [{src, caption, alt}]
  var current = 0;

  function itemFromLink(a) {
    var thumb = a.querySelector('img');
    return { src: a.getAttribute('href'), caption: a.getAttribute('data-caption') || '', alt: thumb ? thumb.alt : '' };
  }
  function slideshowFor(a) {
    var list = null;
    try { list = JSON.parse(a.getAttribute('data-gallery') || 'null'); } catch (err) { list = null; }
    if (Array.isArray(list) && list.length) return list;
    var group = a.getAttribute('data-lightbox');
    return allLinks().filter(function (l) { return l.getAttribute('data-lightbox') === group; }).map(itemFromLink);
  }

  function show(i) {
    current = (i + items.length) % items.length;
    var item = items[current];
    resetZoom();
    img.src = item.src;
    img.alt = item.alt || '';
    caption.textContent = item.caption || '';
    caption.hidden = !caption.textContent;
  }

  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-lightbox]') : null;
    if (!a || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    items = slideshowFor(a);
    var start = 0;
    var href = a.getAttribute('href');
    items.forEach(function (item, i) { if (item.src === href) start = i; });
    if (!items.length) items = [itemFromLink(a)];
    prev.hidden = next.hidden = items.length < 2;
    show(start);
    if (!box.open) box.showModal();
  });

  box.querySelector('.lb-close').addEventListener('click', function () { box.close(); });
  prev.addEventListener('click', function () { show(current - 1); });
  next.addEventListener('click', function () { show(current + 1); });
  // A click on the backdrop or the image closes it. On a zoomed image, a tap zooms back out instead,
  // and the click a touch gesture ends with is ignored.
  var lastGesture = 0;
  box.addEventListener('click', function (e) {
    if (Date.now() - lastGesture < 400) return;
    if (scale > 1) {
      if (e.target === img) { animate(); resetZoom(); }
      return;
    }
    if (e.target === box || e.target === img || e.target.tagName === 'FIGURE') box.close();
  });
  box.addEventListener('keydown', function (e) {
    if (items.length < 2) return;
    if (e.key === 'ArrowLeft') { show(current - 1); e.preventDefault(); }
    if (e.key === 'ArrowRight') { show(current + 1); e.preventDefault(); }
  });
  box.addEventListener('close', function () {
    img.removeAttribute('src');
    resetZoom();
  });

  // Touch screens:
  // - pinch to zoom (up to 5x), then drag with one finger to look around
  // - at normal size, swipe left/right for the next image and swipe down to close
  var figure = box.querySelector('figure');
  var MAX_SCALE = 5;
  var scale = 1, tx = 0, ty = 0;
  var mode = null; // 'pinch', 'pan', 'swipe' or 'drag' (swiping down)
  var g = {};      // where the current gesture started

  function applyZoom() {
    img.style.transform = scale === 1 ? '' : 'translate(' + tx + 'px,' + ty + 'px) scale(' + scale + ')';
  }
  function resetZoom() {
    scale = 1; tx = 0; ty = 0;
    applyZoom();
  }
  function animate() {
    img.style.transition = 'transform 0.2s';
    figure.style.transition = 'transform 0.2s, opacity 0.2s';
  }
  // Stops a zoomed image's edges from coming in past the screen's edges, so it can't be dragged away.
  // Along a side where the zoomed image is still smaller than the screen, it stays where it is.
  function clampPan() {
    var w = img.offsetWidth * scale / 2, h = img.offsetHeight * scale / 2;
    var r = img.getBoundingClientRect();
    var cx = r.left + r.width / 2 - tx, cy = r.top + r.height / 2 - ty;
    var vw = window.innerWidth, vh = window.innerHeight;
    tx = w * 2 > vw ? Math.max(vw - w - cx, Math.min(w - cx, tx)) : 0;
    ty = h * 2 > vh ? Math.max(vh - h - cy, Math.min(h - cy, ty)) : 0;
  }
  function distance(t) {
    return Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY);
  }
  function midpoint(t) {
    return { x: (t[0].clientX + t[1].clientX) / 2, y: (t[0].clientY + t[1].clientY) / 2 };
  }
  function startGesture(touches) {
    img.style.transition = 'none';
    figure.style.transition = 'none';
    if (touches.length === 2) {
      // The image's center without the zoom transform: zooming happens around it.
      var r = img.getBoundingClientRect();
      mode = 'pinch';
      g = { dist: distance(touches), mid: midpoint(touches), scale: scale, tx: tx, ty: ty,
            cx: r.left + r.width / 2 - tx, cy: r.top + r.height / 2 - ty };
    } else if (touches.length === 1) {
      mode = scale > 1 ? 'pan' : 'swipe';
      g = { x: touches[0].clientX, y: touches[0].clientY, tx: tx, ty: ty };
    } else {
      mode = null;
    }
  }

  box.addEventListener('touchstart', function (e) { startGesture(e.touches); }, { passive: true });
  box.addEventListener('touchmove', function (e) {
    var t = e.touches;
    if (mode === 'pinch' && t.length === 2) {
      e.preventDefault();
      var s = Math.min(MAX_SCALE, Math.max(0.6, g.scale * distance(t) / g.dist));
      var m = midpoint(t);
      // Keep the point that was under the fingers under them as they move and spread.
      tx = m.x - g.cx - (g.mid.x - g.cx - g.tx) * s / g.scale;
      ty = m.y - g.cy - (g.mid.y - g.cy - g.ty) * s / g.scale;
      scale = s;
      applyZoom();
    } else if (mode === 'pan' && t.length === 1) {
      e.preventDefault();
      if (Math.abs(t[0].clientX - g.x) + Math.abs(t[0].clientY - g.y) > 10) g.moved = true;
      tx = g.tx + t[0].clientX - g.x;
      ty = g.ty + t[0].clientY - g.y;
      applyZoom();
    } else if ((mode === 'swipe' || mode === 'drag') && t.length === 1) {
      var dx = t[0].clientX - g.x, dy = t[0].clientY - g.y;
      if (mode === 'swipe' && dy > 10 && dy > Math.abs(dx)) mode = 'drag';
      if (mode !== 'drag') return;
      e.preventDefault();
      var d = Math.max(0, dy);
      figure.style.transform = 'translateY(' + d + 'px)';
      figure.style.opacity = String(Math.max(0.3, 1 - d / 400));
    }
  }, { passive: false });
  box.addEventListener('touchend', function (e) {
    var ended = mode;
    var end = e.changedTouches[0];
    animate();
    if (ended === 'pinch' || (ended === 'pan' && g.moved)) {
      lastGesture = Date.now();
      if (scale < 1.05) {
        resetZoom();
      } else {
        clampPan();
        applyZoom();
      }
    } else if (ended === 'drag') {
      lastGesture = Date.now();
      if (end.clientY - g.y > 100) {
        box.close();
        figure.style.transition = 'none';
      }
      figure.style.transform = '';
      figure.style.opacity = '';
    } else if (ended === 'swipe') {
      var dx = end.clientX - g.x, dy = end.clientY - g.y;
      if (items.length > 1 && Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) {
        lastGesture = Date.now();
        show(current + (dx < 0 ? 1 : -1));
      }
    }
    // Lifting one finger of a pinch carries on as a pan with the other.
    if (e.touches.length === 1 && ended === 'pinch') {
      startGesture(e.touches);
      if (mode === 'swipe') mode = null;
    } else if (!e.touches.length) {
      mode = null;
    }
  });
  box.addEventListener('touchcancel', function () {
    mode = null;
    figure.style.transform = '';
    figure.style.opacity = '';
    if (scale < 1.05) resetZoom();
  });
  // Safari's own pinch gestures would zoom the page behind the lightbox.
  box.addEventListener('gesturestart', function (e) { e.preventDefault(); });
})();
