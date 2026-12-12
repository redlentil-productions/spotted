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

  // Swipe left/right on touch screens.
  var startX = null;
  box.addEventListener('touchstart', function (e) { startX = e.touches.length === 1 ? e.touches[0].clientX : null; }, { passive: true });
  box.addEventListener('touchend', function (e) {
    if (startX === null || links.length < 2) return;
    var dx = e.changedTouches[0].clientX - startX;
    if (Math.abs(dx) > 50) show(current + (dx < 0 ? 1 : -1));
    startX = null;
  });
})();
