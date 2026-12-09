// UNAS script tag: "Képgaléria: előnézet 150px + Facebook megosztás gomb"
// Típus: head | Oldalak: plus_page (Plusz oldalak) | Szűrés: allow | Mindig betölt: igen
(function () {
  // 1. Előnézeti képek mérete + megosztás gomb stílusa (csak a Képgaléria blokkban)
  var css = '.page_content--gallery .gallery--type-2 .gallery__img-link{height:150px;}'
    + '.page_content--gallery .gallery--type-2 .gallery__img{height:150px !important;max-height:150px;width:auto;}'
    + '.fp-share{position:absolute;left:50%;bottom:6px;transform:translateX(-50%);z-index:2;display:inline-flex;align-items:center;gap:5px;'
    + 'padding:5px 10px;border-radius:4px;background:#1877f2;color:#fff;font-size:12px;line-height:1;white-space:nowrap;cursor:pointer;}'
    + '.fp-share:hover,.fp-share:focus-visible{background:#145dbf;}.fp-share svg{width:12px;height:12px;fill:currentColor;}';
  var style = document.createElement('style');
  style.id = 'florapack-gallery-size';
  style.appendChild(document.createTextNode(css));
  document.head.appendChild(style);

  // 2. Facebook megosztás: a galéria oldalát osztja meg (Facebook az oldal adatait mutatja, kattintásra a galéria nyílik)
  function shareUrl() {
    var canonical = document.querySelector('link[rel="canonical"]');
    var og = document.querySelector('meta[property="og:url"]');
    var url = (canonical && canonical.href) || (og && og.content) || location.href.split(/[?#]/)[0];
    return 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url);
  }

  var icon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 8V6c0-.9.6-1 1-1h3V1h-4c-4 0-5 3-5 5v2H6v4h3v11h5V12h3.5l.5-4z"/></svg>';

  function init() {
    // Gomb a kép linkjén BELÜL, nem <a>: a PhotoSwipe a galéria összes <a>-ját és a linkek sorrendjét használja
    document.querySelectorAll('.page_content--gallery .gallery__img-link').forEach(function (link) {
      if (link.querySelector('.fp-share')) return;
      var button = document.createElement('span');
      button.className = 'fp-share';
      button.setAttribute('role', 'button');
      button.setAttribute('tabindex', '0');
      button.setAttribute('title', 'Megosztás a Facebookon');
      button.innerHTML = icon + '<span>Megosztás</span>';
      var open = function (event) {
        event.preventDefault();
        event.stopPropagation(); // ne nyiljon meg a nagyítás
        window.open(shareUrl(), 'fbshare', 'width=600,height=500');
      };
      button.addEventListener('click', open);
      button.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') open(event);
      });
      link.appendChild(button);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
