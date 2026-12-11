
Template voucher memakai placeholder (tanpa kode PHP):

Logo :
<img src="{{logo}}" style="height:30px;border:0;">

Hotspotname :
{{hotspotname}}

Username :
{{username}}

Password:
{{password}}

Validity :
{{validity}}

Time Limit :
{{timelimit}}

Data Limit :
{{datalimit}}

Price :
{{price}}

Profile :
{{profile}}

Comment :
{{comment}}

DNS Name Hotspot :
{{dnsname}}

QR Code :
{{qrcode}}

Number Voucher:
 [{{num}}]
<span id="num"> [{{num}}]</span>

Tanggal cetak :
{{date}}

Kondisional (pilih salah satu cabang):
{{#if vc}} ... {{#elif up}} ... {{else}} ... {{/if}}
{{#if qr}} ... {{else}} ... {{/if}}

vc = mode voucher (username = password)
up = mode user + password
qr = tampilkan QR code (qr=yes)

Contoh:
{{#if vc}}Kode Voucher: {{username}}{{#elif up}}Username: {{username}} / Password: {{password}}{{/if}}

Yang TIDAK boleh dipakai saat simpan:
tag PHP (<?php, <?=, ?>), eval, backtick (`), variabel $.
Template lama ber-PHP tetap bisa dicetak (dikonversi otomatis),
tapi tidak bisa disimpan lagi sebelum diubah ke format di atas.
