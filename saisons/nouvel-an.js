/*
 * Habillage du Nouvel An : feux d'artifice, confettis, médaillon « 2027 », compte à rebours jusqu'à minuit.
 * Avant le 1er janvier : ambiance Réveillon. À partir du 1er janvier : « Bonne année 2027 » et le programme de janvier.
 * Ne fait rien si <html> n'a pas la classe « nouvelan » (posée dans l'en-tête aux bonnes dates).
 */
(function () {
  var html = document.documentElement;
  if (!html.classList.contains("nouvelan")) return;
  var de = html.lang === "de";
  var q = location.search;
  var MINUIT = Date.parse("2027-01-01T00:00:00+01:00");
  var annee = Date.now() >= MINUIT || /[?&]annee\b/.test(q);

  var G;
  if (!annee) {
    G = de
      ? { tag: "Silvester · Neujahr · 31. Dezember",
          lead: "<strong>Le 76 feiert den Jahreswechsel.</strong> Donnerstag, 31. Dezember, ab 19 Uhr: Silvesterabend mit dem Orchester Santa Lucia im Saal und DJ Jean Marc im Chalet, 85 € (Kinder bis 16 Jahre 42,50 €). Reservierung nur telefonisch.",
          note: "Frohes Fest!", photo: "Auf 2027!", sceau: "GUTEN RUTSCH · LE 76 · ", rebours: ["Tage", "Std", "Min", "Sek"] }
      : { tag: "Réveillon · Nouvel An · 31 décembre",
          lead: "<strong>Le 76 passe en mode Nouvel An.</strong> Jeudi 31 décembre dès 19h : Réveillon avec l'orchestre Santa Lucia dans la salle et DJ Jean Marc au chalet, 85 € (42,50 € pour les enfants jusqu'à 16 ans). Réservation obligatoire par téléphone.",
          note: "Joyeux Réveillon", photo: "Vivement 2027 !", sceau: "JOYEUX RÉVEILLON · LE 76 · ", rebours: ["jours", "h", "min", "s"] };
  } else {
    G = de
      ? { tag: "Frohes neues Jahr 2027 · Le 76",
          lead: "<strong>Das ganze Team des 76 wünscht Ihnen ein wunderbares Jahr 2027!</strong> Mittagsmenü ab Dienstag, 5. Januar (16 €), Muscheln mit Pommes à volonté am Samstag, 9. Januar (23 €), Bergabend mit Valery's am Samstag, 23. Januar (24,90 €).",
          note: "Prosit Neujahr", photo: "Frohes neues Jahr!", sceau: "FROHES NEUES JAHR · LE 76 · " }
      : { tag: "Bonne année 2027 · Meilleurs vœux du 76",
          lead: "<strong>Toute l'équipe du 76 vous souhaite une très belle année 2027 !</strong> La Formule du midi reprend le mardi 5 janvier (16 €), moules-frites à volonté le samedi 9 janvier (23 €) et soirée montagnarde avec Valery's le samedi 23 janvier (24,90 €).",
          note: "Meilleurs vœux", photo: "Bonne année !", sceau: "BONNE ANNÉE · LE 76 · " };
  }

  var tg = document.querySelector(".hero .tagline"); if (tg) tg.textContent = G.tag;
  var ld = document.querySelector(".hero .lead"); if (ld) ld.innerHTML = G.lead;
  var nt = document.querySelector(".logo-xl .note"); if (nt) nt.textContent = G.note;
  var ph = document.querySelector(".hero-photo .note"); if (ph) ph.textContent = G.photo;
  var tc = document.querySelector('meta[name="theme-color"]'); if (tc) tc.setAttribute("content", "#0a1230");

  // Médaillon « 2027 » : sur le coin de la photo, ou sous le logo s'il n'y a pas de photo
  var med =
    '<svg class="na-medaille" viewBox="0 0 140 140" aria-hidden="true">' +
      '<defs><path id="na-cercle" d="M70 70 m-50 0 a50 50 0 1 1 100 0 a50 50 0 1 1 -100 0"/></defs>' +
      '<circle cx="70" cy="70" r="68" fill="#0a1230"/>' +
      '<circle cx="70" cy="70" r="62" fill="none" stroke="#e0b85a" stroke-width="1" opacity=".6"/>' +
      '<circle cx="70" cy="70" r="38" fill="none" stroke="#e0b85a" stroke-width="1" opacity=".6"/>' +
      '<g class="tourne"><text fill="#f5dc9a" font-family="Jost, system-ui, sans-serif" font-size="11" font-weight="600">' +
        '<textPath href="#na-cercle" textLength="306" lengthAdjust="spacing">' + G.sceau + '</textPath></text></g>' +
      '<text x="70" y="80" text-anchor="middle" fill="#fff" font-family="Playfair Display, Georgia, serif" font-size="27" font-weight="800">2027</text>' +
    '</svg>';
  var photo = document.getElementById("heroPhoto");
  if (photo) photo.insertAdjacentHTML("beforeend", med);
  else {
    var logo = document.querySelector(".logo-xl");
    if (logo) { logo.parentNode.insertAdjacentHTML("afterend", med); var s = document.querySelector(".na-medaille"); if (s) s.classList.add("seul"); }
  }

  // Compte à rebours jusqu'à minuit (seulement avant le 1er janvier)
  if (!annee && ld) {
    var compte = document.createElement("div");
    compte.className = "na-compte"; compte.setAttribute("aria-label", de ? "Countdown bis Mitternacht" : "Compte à rebours jusqu'à minuit");
    ld.insertAdjacentElement("afterend", compte);
    var maj = function () {
      var ms = MINUIT - Date.now();
      if (ms <= 0) { compte.remove(); clearInterval(t); return; }
      var v = [Math.floor(ms / 864e5), Math.floor(ms % 864e5 / 36e5), Math.floor(ms % 36e5 / 6e4), Math.floor(ms % 6e4 / 1e3)];
      compte.innerHTML = v.map(function (x, i) { return "<div><b>" + String(x).padStart(2, "0") + "</b><span>" + G.rebours[i] + "</span></div>"; }).join("");
    };
    var t = setInterval(maj, 1000); maj();
  }

  // Feux d'artifice et confettis
  if (window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;
  var hero = document.getElementById("hero");
  if (!hero) return;
  var couleurs = ["#f5dc9a", "#e0b85a", "#ffffff", "#c9d4ff", "#f3b6c8"];

  var feux = document.createElement("div");
  feux.className = "na-feux"; feux.setAttribute("aria-hidden", "true");
  var nb = window.innerWidth < 700 ? 3 : 5, h = "";
  for (var b = 0; b < nb; b++) {
    var c = couleurs[b % couleurs.length], rayons = "";
    for (var r = 0; r < 14; r++) rayons += '<i style="--c:' + c + ';transform:rotate(' + Math.round(r * 360 / 14) + 'deg)"></i>';
    h += '<div class="bouquet" style="left:' + (10 + Math.random() * 80).toFixed(1) + '%;top:' + (8 + Math.random() * 38).toFixed(1) +
      '%;animation-delay:-' + (b * 4.8 / nb + Math.random() * .6).toFixed(2) + 's;animation-duration:' + (4.2 + Math.random() * 1.6).toFixed(2) + 's">' + rayons + '</div>';
  }
  feux.innerHTML = h;
  hero.insertBefore(feux, hero.firstChild);

  var conf = document.createElement("div");
  conf.className = "na-confettis"; conf.setAttribute("aria-hidden", "true");
  var n = window.innerWidth < 700 ? 14 : 26; h = "";
  for (var i = 0; i < n; i++) {
    h += '<i class="' + (Math.random() < .3 ? "rond" : "") + '" style="--c:' + couleurs[i % couleurs.length] + ';left:' + (Math.random() * 100).toFixed(1) +
      '%;--dx:' + Math.round(Math.random() * 90 - 45) + 'px;animation-duration:' + (8 + Math.random() * 8).toFixed(1) +
      's;animation-delay:-' + (Math.random() * 16).toFixed(1) + 's"></i>';
  }
  conf.innerHTML = h;
  hero.insertBefore(conf, hero.firstChild);
})();
