function RequiredV() {
  var e = document.getElementById("expmode").value,
      t = document.getElementById("validity").style,
      n = document.getElementById("validi");
  if (e === "rem" || e === "remc" || e === "ntf" || e === "ntfc") {
    t.display = "table-row";
    n.type = "text";
    if (n.value === "") {
      n.value = "";
    }
    $("#validi").focus();
  } else {
    t.display = "none";
    n.type = "hidden";
  }
}

function defUserl() {
  var e = document.getElementById("user").value,
      t = document.getElementById("num").style,
      n = document.getElementById("lower").style,
      l = document.getElementById("upper").style,
      o = document.getElementById("upplow").style,
      i = document.getElementById("lower1").style,
      d = document.getElementById("upper1").style,
      a = document.getElementById("upplow1").style,
      c = document.getElementById("mix").style,
      m = document.getElementById("mix1").style,
      s = document.getElementById("mix2").style;
  
  if (e === "up") {
    $("select[name=userl] option:first").html("4");
    $("select[name=char] option:first").html("Random abcd");
    n.display = "block";
    l.display = "block";
    o.display = "block";
    i.display = "none";
    d.display = "none";
    a.display = "none";
    t.display = "none";
    c.display = "block";
    m.display = "block";
    s.display = "block";
  } else if (e === "vc") {
    $("select[name=userl] option:first").html("8");
    $("select[name=char] option:first").html("Random abcd2345");
    n.display = "none";
    l.display = "none";
    o.display = "none";
    i.display = "block";
    d.display = "block";
    a.display = "block";
    t.display = "block";
    c.display = "block";
    m.display = "block";
    s.display = "block";
  }
}

function loader() {
  document.getElementById("loader").style = "display:inline;";
}

function notify(e) {
  var t = $("#notify");
  t.find(".message").text(e);
  t.show();
  var n = $(".message").text(),
      l = 0;
  setInterval(function() {
    $(".message").append("●");
    if (++l == 4) {
      $(".message").text(n);
      l = 0;
    }
  }, 500);
}

function printBT() {
  window.location = "my.bluetoothprint.scheme://";
}

function connect(e) {
  $("#temp").load("./admin.php?id=connect&session=" + e);
}

function stheme(e) {
  $("#temp").load(e);
}

function dellSelected(e) {
  $("#temp").load(e);
}

function loadpage(e) {
  $("#temp").load(e);
}

// Seperti loadpage(), tapi memakai POST + token CSRF (untuk aksi destruktif:
// hapus/aktifkan/nonaktifkan/reset). jQuery .load(url, dataObj) memakai POST
// bila argumen kedua berupa objek. Token diisi dari window.MIKHPAY_CSRF_TOKEN
// (include/headhtml.php). Tanpa token yang valid, index.php/admin.php
// menolak aksi dengan 403.
function postpage(e) {
  $("#temp").load(e, {_csrf_token: window.MIKHPAY_CSRF_TOKEN || ''});
}

// Modal konfirmasi standar admin (Fase 3, v3.2.19): pengganti confirm()
// bawaan browser. Pola kotak konfirmasi custom modal QRIS portal
// (frontpage.php .qris-modal-card: overlay + kartu + tombol Batal/Ya).
// Asinkron: aksi destruktif HANYA jalan lewat callback onYa; klik Batal,
// klik overlay, atau tombol Escape menutup modal tanpa menjalankan apa pun.
// Teks diisi lewat textContent (aman dari injeksi HTML). Judul/pesan dalam
// Bahasa Indonesia dan menyebut nama item yang akan dihapus/direset.
function mpConfirm(judul, pesan, labelTombol, onYa) {
  var lama = document.getElementById("mp-confirm-overlay");
  if (lama && lama.parentNode) {
    lama.parentNode.removeChild(lama);
  }
  var overlay = document.createElement("div");
  overlay.id = "mp-confirm-overlay";
  overlay.className = "mp-confirm-overlay";
  var card = document.createElement("div");
  card.className = "mp-confirm-card";
  card.setAttribute("role", "dialog");
  card.setAttribute("aria-modal", "true");
  var h = document.createElement("h3");
  h.className = "mp-confirm-title";
  h.textContent = judul;
  var p = document.createElement("p");
  p.className = "mp-confirm-msg";
  p.textContent = pesan;
  var row = document.createElement("div");
  row.className = "mp-confirm-actions";
  var btnBatal = document.createElement("button");
  btnBatal.type = "button";
  btnBatal.className = "mp-confirm-btn mp-confirm-cancel";
  btnBatal.textContent = "Batal";
  var btnYa = document.createElement("button");
  btnYa.type = "button";
  btnYa.className = "mp-confirm-btn mp-confirm-ok";
  btnYa.textContent = labelTombol || "Ya";
  function tutup() {
    if (overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
    document.removeEventListener("keydown", onKey);
  }
  function onKey(e) {
    if (e.key === "Escape") {
      tutup();
    }
  }
  btnBatal.onclick = tutup;
  overlay.onclick = function(e) {
    if (e.target === overlay) {
      tutup();
    }
  };
  btnYa.onclick = function() {
    tutup();
    if (typeof onYa === "function") {
      onYa();
    }
  };
  document.addEventListener("keydown", onKey);
  row.appendChild(btnBatal);
  row.appendChild(btnYa);
  card.appendChild(h);
  card.appendChild(p);
  card.appendChild(row);
  overlay.appendChild(card);
  document.body.appendChild(overlay);
  btnBatal.focus();
}

function sortTable(e, t, n) {
  var l, o = e.tBodies[0],
      i = Array.prototype.slice.call(o.rows, 0);
  n = -(+n || -1);
  i = i.sort(function(e, l) {
    return n * e.cells[t].textContent.trim().localeCompare(l.cells[t].textContent.trim());
  });
  for (l = 0; l < i.length; ++l) {
    o.appendChild(i[l]);
  }
}

function makeSortable(e) {
  var t, n = e.tHead;
  if (n && (n = n.rows[0]) && (n = n.cells), n) {
    for (t = n.length; --t >= 0;) {
      !function(t) {
        var l = 1;
        n[t].addEventListener("click", function() {
          sortTable(e, t, l = 1 - l);
        });
      }(t);
    }
  }
}

function makeAllSortable(e) {
  var t = (e = e || document.body).getElementsByTagName("table"),
      n = t.length;
  for (; --n >= 0;) {
    makeSortable(t[n]);
  }
}

$(".main-container").fadeIn(400);
$("#loading").hide();

var idleto;
var idtoElem = document.getElementById("idto");
var idto = idtoElem ? idtoElem.innerHTML : "disable";

function idleTimer() {
  var e = document.getElementById("timer");
  function t() {
    e.innerHTML = idleto;
  }
  window.onmousemove = t;
  window.onmousedown = t;
  window.onclick = t;
  window.onscroll = t;
  window.onkeypress = t;
}

function startTimer() {
  var e = document.getElementById("logout"),
      t = document.getElementById("timer"),
      n = t.innerHTML.split(/[:]+/),
      l = n[0],
      o = checkSecond(n[1] - 1);
  if (o == 59) {
    l -= 1;
  }
  if (l == 0 && o == 0) {
    t.innerHTML = "0:00";
    e.click();
  }
  t.innerHTML = l + ":" + o;
  setTimeout(startTimer, 1000);
}

function checkSecond(e) {
  if (e < 10 && e >= 0) {
    e = "0" + e;
  }
  if (e < 0) {
    e = "59";
  }
  return e;
}

idleto = (idto == "" || idto == "0" || idto == "disable") ? "10:00" : idto + ":00";
var timerElem = document.getElementById("timer");
if (timerElem) {
  timerElem.innerHTML = idleto;
}

var url = window.location.href,
    getID = url.split("=")[1];

if (getID !== "login" && idto !== "disable") {
  idleTimer();
  startTimer();
}

// ─── Drawer navigasi HP (Fase 5, v3.2.21) ───
// Tombol #openNav/#closeNav sudah ada di include/menu.php sejak Mikhmon
// hulu, tapi tidak ada satu pun pengikat JS di repo ini (mekanisme lamanya
// hidup di js/mikhmon-ui.{theme}.min.js hulu, yang tidak ada di repo)
// sehingga kedua tombol itu mati. Blok ini mengaktifkannya kembali.
//   ≤768px: sidebar jadi drawer lewat class mp-nav-open di <body>.
//     Buka: #openNav. Tutup: #closeNav, klik scrim #mpNavScrim, tombol
//     Escape, atau klik tautan menu di dalam drawer. Pemilih sesi router,
//     pemilih bahasa, dan idle timer dipindah ke #mpDrawerTools di dalam
//     drawer (dikembalikan ke navbar saat layar melebar lagi).
//   >768px: kedua tombol memakai mekanisme lama (inline style width
//     210px/0 di #sidenav + margin-left #main — dipetakan CSS di
//     modern-override.css) sehingga sidebar desktop tetap bisa dilipat.
//     Lipatan desktop juga ditandai class mp-nav-collapsed di <body>
//     (dipakai CSS untuk menyembunyikan #brand — tanpa :has(), N6).
// Tidak ada signature yang diubah: postpage/notify/sortTable/mpConfirm
// tetap seperti sebelumnya.
(function() {
  var mq = window.matchMedia("(max-width: 768px)");
  var sidenav = document.getElementById("sidenav");
  var main = document.getElementById("main");
  var openBtn = document.getElementById("openNav");
  var closeBtn = document.getElementById("closeNav");
  var scrim = document.getElementById("mpNavScrim");
  var drawerTools = document.getElementById("mpDrawerTools");
  var navbarRight = document.querySelector(".navbar-right");

  if (!sidenav || !openBtn || !closeBtn) {
    return;
  }

  // Perkakas navbar yang pindah ke drawer di HP (urutan tampil di drawer:
  // sesi, bahasa, idle timer). Posisi asal disimpan untuk dikembalikan.
  var drawerItems = [];
  if (navbarRight && drawerTools) {
    var nodes = [
      navbarRight.querySelector("select.connect"),
      navbarRight.querySelector("select.slang"),
      navbarRight.querySelector('a[title="Idle Timeout"]')
    ];
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i]) {
        drawerItems.push({ node: nodes[i], parent: nodes[i].parentNode, next: nodes[i].nextSibling });
      }
    }
  }

  function mpIsMobile() {
    return mq.matches;
  }

  function mpPlaceTools() {
    if (!drawerItems.length) {
      return;
    }
    var i, item;
    if (mpIsMobile()) {
      for (i = 0; i < drawerItems.length; i++) {
        drawerTools.appendChild(drawerItems[i].node);
      }
    } else {
      // Kembalikan dari yang paling akhir supaya nextSibling tetap valid.
      for (i = drawerItems.length - 1; i >= 0; i--) {
        item = drawerItems[i];
        item.parent.insertBefore(item.node, item.next);
      }
    }
  }

  function mpOpenNav() {
    if (mpIsMobile()) {
      document.body.classList.add("mp-nav-open");
    } else {
      sidenav.style.width = "210px";
      // Penanda class untuk CSS (ganti body:has(...) — N6): brand tampil lagi.
      document.body.classList.remove("mp-nav-collapsed");
      if (main) {
        main.style.marginLeft = "210px";
      }
      openBtn.style.display = "none";
      closeBtn.style.display = "block";
    }
  }

  function mpCloseNav() {
    if (mpIsMobile()) {
      document.body.classList.remove("mp-nav-open");
    } else {
      sidenav.style.width = "0";
      // Penanda class untuk CSS (ganti body:has(...) — N6): brand disembunyikan.
      document.body.classList.add("mp-nav-collapsed");
      if (main) {
        main.style.marginLeft = "0";
      }
      openBtn.style.display = "block";
      closeBtn.style.display = "none";
    }
  }

  openBtn.addEventListener("click", function(e) {
    e.preventDefault();
    mpOpenNav();
  });
  closeBtn.addEventListener("click", function(e) {
    e.preventDefault();
    mpCloseNav();
  });
  if (scrim) {
    scrim.addEventListener("click", mpCloseNav);
  }
  document.addEventListener("keydown", function(e) {
    if (e.key === "Escape" && document.body.classList.contains("mp-nav-open")) {
      mpCloseNav();
    }
  });
  // Klik tautan menu menutup drawer (hanya HP). Tombol grup dropdown
  // bukan tautan sehingga submenu tetap bisa dibuka-tutup; tautan tanpa
  // href nyata (mis. jangkar idle timer) tidak menutup drawer.
  sidenav.addEventListener("click", function(e) {
    if (!mpIsMobile() || !e.target.closest) {
      return;
    }
    var link = e.target.closest("a[href]");
    if (!link) {
      return;
    }
    var href = link.getAttribute("href") || "";
    if (href !== "" && href !== "javascript:void(0)" && href.charAt(0) !== "#") {
      mpCloseNav();
    }
  });

  // Pindah perkakas saat melewati breakpoint; saat masuk HP, bersihkan
  // inline style peninggalan lipatan desktop supaya drawer mulai bersih.
  function mpOnBreakpoint() {
    if (mpIsMobile()) {
      document.body.classList.remove("mp-nav-open");
      // Inline width desktop dibersihkan di bawah, jadi penanda lipatan
      // desktop ikut dibersihkan (kalau tidak, di rentang 750-768px aturan
      // sembunyi-brand desktop masih cocok dengan class ini).
      document.body.classList.remove("mp-nav-collapsed");
      sidenav.style.width = "";
      if (main) {
        main.style.marginLeft = "";
      }
      openBtn.style.display = "";
      closeBtn.style.display = "";
    } else {
      document.body.classList.remove("mp-nav-open");
    }
    mpPlaceTools();
  }
  if (typeof mq.addEventListener === "function") {
    mq.addEventListener("change", mpOnBreakpoint);
  } else if (typeof mq.addListener === "function") {
    mq.addListener(mpOnBreakpoint);
  }
  mpPlaceTools();
})();
