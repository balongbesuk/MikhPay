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

// v3.2.54: timer idle tampil netral; kelas mp-timer-soon (oranye di
// CSS) hanya saat sisa waktu di bawah 1 menit.
function mpTimerSoon(e) {
  if (!e) {
    return;
  }
  var parts = String(e.innerHTML).split(/[:]+/);
  var total = (parseInt(parts[0], 10) || 0) * 60 + (parseInt(parts[1], 10) || 0);
  e.classList.toggle("mp-timer-soon", total > 0 && total < 60);
}

function idleTimer() {
  var e = document.getElementById("timer");
  function t() {
    e.innerHTML = idleto;
    mpTimerSoon(e);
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
  mpTimerSoon(t);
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
  mpTimerSoon(timerElem);
}

var url = window.location.href,
    getID = url.split("=")[1];

if (getID !== "login" && idto !== "disable") {
  idleTimer();
  startTimer();
}

// ─── Menu HP bottom sheet + navigasi bawah (v3.2.40) ───
// Di HP (≤768px) #sidenav jadi bottom sheet yang meluncur naik dari
// bawah (CSS), dibuka tombol "Lainnya" pada navigasi bawah 5 tombol
// (#mpBottomMore), ditutup lewat scrim #mpNavScrim, tombol tutup
// #mpSheetClose, tombol Escape, seret pegangan #mpSheetGrab ke bawah,
// atau klik tautan menu di dalam sheet. Di desktop #sidenav tetap
// sidebar permanen. Pemilih router/bahasa + idle timer tinggal di blok
// bawah sidebar (include/menu.php), tidak ada pemindahan node.
// Dropdown grup menu kini diikat di sini (kelas menu-open pada
// .dropdown-container + mp-open pada tombolnya) menggantikan pengikat
// hulu mikhmon-ui.min.js yang tidak ada di repo: handler capture di
// #sidenav berjalan sebelum handler hulu pada tombol itu sendiri dan
// menghentikannya, supaya tidak ada toggle ganda. Signature fungsi
// lain tidak berubah.
(function() {
  var mq = window.matchMedia("(max-width: 768px)");
  var sidenav = document.getElementById("sidenav");
  var scrim = document.getElementById("mpNavScrim");
  var moreBtn = document.getElementById("mpBottomMore");
  var closeBtn = document.getElementById("mpSheetClose");
  var grab = document.getElementById("mpSheetGrab");

  if (!sidenav) {
    return;
  }

  function mpIsOpen() {
    return document.body.classList.contains("mp-nav-open");
  }
  function mpOpenNav() {
    sidenav.style.transform = "";
    document.body.classList.add("mp-nav-open");
    if (moreBtn) {
      moreBtn.setAttribute("aria-expanded", "true");
    }
  }
  function mpCloseNav() {
    document.body.classList.remove("mp-nav-open");
    sidenav.style.transform = "";
    if (moreBtn) {
      moreBtn.setAttribute("aria-expanded", "false");
    }
  }

  if (moreBtn) {
    moreBtn.addEventListener("click", function() {
      if (mpIsOpen()) {
        mpCloseNav();
      } else {
        mpOpenNav();
      }
    });
  }
  if (closeBtn) {
    closeBtn.addEventListener("click", mpCloseNav);
  }
  if (scrim) {
    scrim.addEventListener("click", mpCloseNav);
  }
  document.addEventListener("keydown", function(e) {
    if (e.key === "Escape" && mpIsOpen()) {
      mpCloseNav();
    }
  });

  // Dropdown grup menu (desktop + sheet HP): satu handler capture.
  sidenav.addEventListener("click", function(e) {
    if (!e.target.closest) {
      return;
    }
    var btn = e.target.closest(".dropdown-btn");
    if (!btn || !sidenav.contains(btn)) {
      return;
    }
    e.preventDefault();
    e.stopPropagation();
    var container = btn.nextElementSibling;
    if (!container || !container.classList.contains("dropdown-container")) {
      return;
    }
    var willOpen = !container.classList.contains("menu-open");
    // v3.2.54 akordeon: membuka satu grup menutup semua grup lain
    // (desktop + bottom sheet HP memakai struktur yang sama).
    if (willOpen) {
      var others = sidenav.querySelectorAll(".dropdown-btn.mp-open");
      for (var i = 0; i < others.length; i++) {
        if (others[i] === btn) {
          continue;
        }
        others[i].classList.remove("mp-open");
        others[i].setAttribute("aria-expanded", "false");
        var otherContainer = others[i].nextElementSibling;
        if (otherContainer && otherContainer.classList.contains("dropdown-container")) {
          otherContainer.classList.remove("menu-open");
          otherContainer.style.display = "";
        }
      }
    }
    container.classList.toggle("menu-open", willOpen);
    btn.classList.toggle("mp-open", willOpen);
    btn.setAttribute("aria-expanded", willOpen ? "true" : "false");
    // Netralkan gaya inline peninggalan pengikat hulu bila sempat jalan.
    container.style.display = "";
  }, true);

  // Kepala grup bisa dibuka-tutup dari keyboard (Enter/Spasi).
  sidenav.addEventListener("keydown", function(e) {
    if ((e.key !== "Enter" && e.key !== " ") || !e.target.closest) {
      return;
    }
    var btn = e.target.closest(".dropdown-btn");
    if (!btn || !sidenav.contains(btn)) {
      return;
    }
    e.preventDefault();
    btn.click();
  });

  // Klik tautan menu menutup sheet (hanya HP). Tombol grup dropdown
  // bukan tautan sehingga submenu tetap bisa dibuka-tutup; tautan tanpa
  // href nyata (mis. tombol tema) tidak menutup sheet.
  sidenav.addEventListener("click", function(e) {
    if (!mq.matches || !e.target.closest) {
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

  // Seret pegangan ke bawah untuk menutup sheet (Pointer Events, tanpa
  // pustaka). Hanya area pegangan yang menangkap seretan (touch-action:
  // none di CSS), isi sheet tetap bisa di-scroll seperti biasa. Lepas
  // sesudah turun >90px menutup sheet; selain itu sheet kembali naik.
  if (grab && window.PointerEvent) {
    var dragStartY = null;
    var dragDy = 0;
    grab.addEventListener("pointerdown", function(e) {
      if (!mq.matches || !mpIsOpen()) {
        return;
      }
      if (e.target.closest && e.target.closest("#mpSheetClose")) {
        return;
      }
      dragStartY = e.clientY;
      dragDy = 0;
      sidenav.classList.add("mp-sheet-dragging");
      if (grab.setPointerCapture) {
        try { grab.setPointerCapture(e.pointerId); } catch (err) {}
      }
    });
    grab.addEventListener("pointermove", function(e) {
      if (dragStartY === null) {
        return;
      }
      dragDy = Math.max(0, e.clientY - dragStartY);
      sidenav.style.transform = "translateY(" + dragDy + "px)";
    });
    function mpDragEnd() {
      if (dragStartY === null) {
        return;
      }
      var shouldClose = dragDy > 90;
      dragStartY = null;
      dragDy = 0;
      sidenav.classList.remove("mp-sheet-dragging");
      sidenav.style.transform = "";
      if (shouldClose) {
        mpCloseNav();
      }
    }
    grab.addEventListener("pointerup", mpDragEnd);
    grab.addEventListener("pointercancel", mpDragEnd);
  }

  // Melebar melewati breakpoint: sheet selalu tertutup (sidebar desktop
  // tampil permanen lewat CSS).
  function mpOnBreakpoint() {
    if (!mq.matches) {
      mpCloseNav();
    }
  }
  if (typeof mq.addEventListener === "function") {
    mq.addEventListener("change", mpOnBreakpoint);
  } else if (typeof mq.addListener === "function") {
    mq.addListener(mpOnBreakpoint);
  }
})();

// ─── Popup menu avatar HP ───
// Pengikat klik ikon avatar "A" (#mpAvatarBtn -> #mpAvatarMenu) TIDAK
// lagi di berkas ini: sejak v3.2.51 pengikatnya inline di
// include/menu.php tepat sesudah markup appbar. Bukti live v3.2.49:
// ikon A berstatus collapsed/haspopup tetapi kliknya mengikuti
// tautan href (navigasi), artinya pengikat di dasar halaman ini
// (dimuat sesudah highcharts + mikhmon-ui hulu) tidak bekerja live.
// Jangan pasang pengikat avatar kedua di sini — dua pengikat akan
// toggle ganda (popup membuka lalu langsung menutup pada klik yang
// sama).
