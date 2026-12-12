// Opens images linked with data-lightbox in an overlay instead of following the link.
// Without JavaScript the links still go to the full image.
(function () {
  var links = Array.prototype.slice.call(document.querySelectorAll('a[data-lightbox]'));
  if (!links.length || typeof HTMLDialogElement !== 'function') return;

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
  var current = 0;
  prev.hidden = next.hidden = links.length < 2;

  function show(i) {
    current = (i + links.length) % links.length;
    var a = links[current];
    var thumb = a.querySelector('img');
    img.src = a.href;
    img.alt = thumb ? thumb.alt : '';
    caption.textContent = a.getAttribute('data-caption') || '';
    caption.hidden = !caption.textContent;
  }

  links.forEach(function (a, i) {
    a.addEventListener('click', function (e) {
      if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      show(i);
      if (!box.open) box.showModal();
    });
  });

  box.querySelector('.lb-close').addEventListener('click', function () { box.close(); });
  prev.addEventListener('click', function () { show(current - 1); });
  next.addEventListener('click', function () { show(current + 1); });
  // A click on the backdrop or the image itself closes it.
  box.addEventListener('click', function (e) {
    if (e.target === box || e.target === img || e.target.tagName === 'FIGURE') box.close();
  });
  box.addEventListener('keydown', function (e) {
    if (links.length < 2) return;
    if (e.key === 'ArrowLeft') { show(current - 1); e.preventDefault(); }
    if (e.key === 'ArrowRight') { show(current + 1); e.preventDefault(); }
  });
  box.addEventListener('close', function () { img.removeAttribute('src'); });

  // Touch screens: swipe left/right for the next image, swipe down to close.
  // While swiping down, the image follows the finger and fades.
  var figure = box.querySelector('figure');
  var startX = null, startY = 0, dragging = false;
  function resetDrag() {
    figure.style.transform = '';
    figure.style.opacity = '';
  }
  box.addEventListener('touchstart', function (e) {
    startX = e.touches.length === 1 ? e.touches[0].clientX : null;
    startY = startX === null ? 0 : e.touches[0].clientY;
    dragging = false;
    figure.style.transition = 'none';
  }, { passive: true });
  box.addEventListener('touchmove', function (e) {
    if (startX === null) return;
    var dx = e.touches[0].clientX - startX;
    var dy = e.touches[0].clientY - startY;
    if (!dragging && dy > 10 && dy > Math.abs(dx)) dragging = true;
    if (!dragging) return;
    e.preventDefault();
    var d = Math.max(0, dy);
    figure.style.transform = 'translateY(' + d + 'px)';
    figure.style.opacity = String(Math.max(0.3, 1 - d / 400));
  }, { passive: false });
  box.addEventListener('touchend', function (e) {
    if (startX === null) return;
    var dx = e.changedTouches[0].clientX - startX;
    var dy = e.changedTouches[0].clientY - startY;
    figure.style.transition = 'transform 0.2s, opacity 0.2s';
    if (dragging) {
      if (dy > 100) {
        box.close();
        figure.style.transition = 'none';
      }
      resetDrag();
    } else if (links.length > 1 && Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) {
      show(current + (dx < 0 ? 1 : -1));
    }
    startX = null;
    dragging = false;
  });
  box.addEventListener('touchcancel', function () {
    startX = null;
    dragging = false;
    resetDrag();
  });
})();
