/* Audience du site du 76 : compteur maison, sans cookie, sans donnée personnelle.
   Envoie la page vue, le site d'où l'on vient et la largeur d'écran à /api/stats.php. */
(function () {
  try {
    if (navigator.webdriver || document.visibilityState === 'prerender' || location.hostname.indexOf('le76.fr') === -1) return;
    var u = new URLSearchParams(location.search).get('utm_source') || '';
    var d = JSON.stringify({ p: location.pathname, r: document.referrer || '', u: u, w: screen.width || 0, l: document.documentElement.lang || '' });
    if (navigator.sendBeacon) navigator.sendBeacon('/api/stats.php', new Blob([d], { type: 'text/plain' }));
    else fetch('/api/stats.php', { method: 'POST', body: d, keepalive: true });
  } catch (e) { /* le compteur ne doit jamais gêner la page */ }
})();
