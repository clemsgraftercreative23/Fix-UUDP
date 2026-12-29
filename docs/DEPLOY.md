# Panduan deploy UUDP ke production

Tidak ada staging, jadi alurnya: **uji di lokal → deploy ke production → cek oleh tim → buka → pantau**.

![Alur deploy ke production](alur-deploy.png)

Versi cetak: [alur-deploy.pdf](alur-deploy.pdf)

Lingkungan: Ubuntu 24.04, NGINX, PHP-FPM 8.6, MySQL 8, Supervisor. Aplikasi ada di `/var/www/html/uudp`.
Selalu tulis `php8.6`, bukan `php`, supaya versinya pasti sama dengan yang dipakai website. Folder staging masih memakai `php7.4`.
Ganti `USER`, `NAMA_DB`, dan `DOMAIN` sesuai server.

## 1. Uji E2E di lokal

Lingkungan lokal sudah disiapkan dengan Docker (PHP 8.6 dan MySQL 8):

```bash
cp .env.example .env
docker compose up -d --wait
docker compose exec -u www-data app composer install
docker compose exec -u www-data app php artisan key:generate
sed -E '/^CREATE DATABASE /d; /^USE /d' dump-production.sql | docker compose exec -T db sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
docker compose exec -T db sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e "UPDATE apis SET token=\"\", session=\"\""'
docker compose exec -u www-data app php artisan migrate
```

Aplikasinya ada di http://localhost:8000. Biarkan token Fonnte dan Accurate di `.env` lokal **kosong**, supaya tidak ada
WhatsApp atau pembayaran yang terkirim ke sistem asli. File dump berisi data karyawan: jangan di-commit dan jangan dibagikan.

Jalankan test otomatis. Semuanya harus lolos:

```bash
docker compose exec -u www-data app vendor/bin/phpunit
```

Lalu coba di browser sampai selesai, dengan akun dari tiap jabatan:

| # | Yang dicoba | Hasil yang benar |
|---|---|---|
| 1 | Buat klaim driver, travel, dan entertainment beserta bukti | Tersimpan, total benar, bukti bisa dibuka |
| 2 | Simpan draft, buka lagi, lalu submit | Isi dan bukti utuh |
| 3 | Approve dari Head Dept sampai Finance Manager | Naik satu tahap tiap kali |
| 4 | Reject, perbaiki, ajukan lagi | Mulai lagi dari Pending |
| 5 | Settlement, lalu reset settlement | Status berubah, nominal tetap |
| 6 | Print dan export | Terbuka, nominal sama dengan di layar |
| 7 | Fitur yang diubah di rilis ini | Sesuai permintaan |

Kalau ada yang gagal, perbaiki lalu uji ulang dari awal.

## 2. Siapkan rilis

- Pilih jam sepi dan beri tahu pengguna.
- Tentukan siapa yang men-deploy, siapa yang mengecek, dan siapa yang memutuskan rollback.
- Ajak satu orang finance untuk mendampingi langkah 7.

## 3. Nyalakan mode pemeliharaan

Lakukan **sebelum** backup, supaya tidak ada transaksi yang masuk setelah backup dibuat.

```bash
cd /var/www/html/uudp
git status --short        # harus kosong; kalau tidak, cari tahu dulu perubahan siapa
sudo -u www-data php8.6 artisan down --retry=60 --secret=KODE_RAHASIA
sudo supervisorctl stop uudp-queue
```

Ganti `KODE_RAHASIA` dengan teks acak. Tim tetap bisa masuk dengan membuka `https://DOMAIN/KODE_RAHASIA` sekali;
setelah itu browser mereka melewati mode pemeliharaan.

## 4. Backup

```bash
git rev-parse HEAD | tee ~/uudp-versi-lama.txt
mkdir -p ~/backup && chmod 700 ~/backup
mysqldump --single-transaction --no-tablespaces -u USER -p NAMA_DB | gzip > ~/backup/db-$(date +%F-%H%M).sql.gz
sudo tar czf ~/backup/images-$(date +%F-%H%M).tar.gz public/images

# Pastikan bisa dibuka: baris terakhirnya harus "Dump completed"
zcat "$(ls -t ~/backup/db-*.sql.gz | head -1)" | tail -1
```

Simpan data pembanding, yaitu jumlah dan total klaim yang sudah disetujui (3) dan dicairkan (5):

```bash
cat > ~/pembanding.sql <<'SQL'
SELECT reimbursement_type, status, COUNT(*) AS jumlah, SUM(nominal_pengajuan) AS total
FROM reimbursement WHERE status IN (3, 5) GROUP BY 1, 2 ORDER BY 1, 2;
SQL
mysql -u USER -p NAMA_DB < ~/pembanding.sql | tee ~/sebelum.txt
```

Hasilnya harus berisi angka. Kalau kosong, perbaiki dulu; pembanding yang kosong tidak ada gunanya.

## 5. Pasang versi baru

```bash
git fetch origin && git checkout master && git pull --ff-only
php8.6 $(command -v composer) install --no-dev
sudo -u www-data php8.6 artisan migrate --pretend     # baca dulu apa yang akan berubah, lalu:
sudo -u www-data php8.6 artisan migrate --force
sudo -u www-data php8.6 artisan config:clear
sudo -u www-data php8.6 artisan view:clear
sudo systemctl reload php8.6-fpm
```

Cukup sekali: pastikan blok `server { }` di NGINX memuat aturan untuk folder upload, lalu muat ulang NGINX.
NGINX tidak membaca `.htaccess`.

```nginx
include /var/www/html/uudp/deploy/nginx/uudp-uploads.conf;
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

Jangan jalankan `composer update` (versi package jadi berbeda dari yang sudah diuji) atau `artisan route:cache`
(gagal karena dua route memakai nama `home`).

## 6. Cek sebelum dibuka

Aplikasi masih dalam mode pemeliharaan, jadi pengguna belum terdampak kalau ada masalah.

- [ ] Login berhasil dengan akun karyawan, atasan, finance, dan owner
- [ ] Daftar klaim dan satu detail dari tiap jenis klaim terbuka
- [ ] Beberapa klaim lama yang sudah disetujui dibuka, dan nominalnya tidak berubah
- [ ] Tidak ada error baru: `grep -E 'ERROR|CRITICAL' storage/logs/laravel-$(TZ=Asia/Jakarta date +%F).log | tail`
- [ ] Data pembanding sama: `test -s ~/sebelum.txt && mysql -u USER -p NAMA_DB < ~/pembanding.sql | diff ~/sebelum.txt - && echo SAMA`

**Aman dibuka?** Kalau tidak, langsung ke [Rollback](#rollback).

## 7. Buka aplikasi, lalu uji E2E

```bash
sudo supervisorctl start uudp-queue
sudo -u www-data php8.6 artisan up
```

Jangan membuat klaim palsu. Dampingi **satu klaim nyata bernilai kecil** dari awal sampai akhir. Ini pertama
kalinya Accurate dan WhatsApp benar-benar dicoba, karena di lokal tokennya dikosongkan.

- [ ] Karyawan mengajukan klaim, WhatsApp sampai ke atasan
- [ ] Approve naik satu tahap tiap kali, sampai siap dicairkan
- [ ] Settlement berhasil
- [ ] Sync Accurate berhasil, dan di Accurate ada **tepat satu** pembayaran dengan bank, nominal, dan tanggal yang benar

**Semua normal?** Kalau tidak, ke [Rollback](#rollback).

## 8. Pantau

Minimal 2 jam pertama, lalu cek lagi besok paginya.

```bash
tail -f storage/logs/laravel-$(TZ=Asia/Jakarta date +%F).log | grep -E 'ERROR|CRITICAL'
sudo supervisorctl status uudp-queue
```

Simpan backup minimal sampai rilis berikutnya.

## Rollback

Lakukan kalau login atau approval gagal untuk semua orang, nominal klaim lama berubah, atau pembayaran tercatat
dua kali di Accurate. Masalah kecil yang bisa segera dibetulkan tidak perlu rollback.

```bash
cd /var/www/html/uudp
sudo -u www-data php8.6 artisan down --secret=KODE_RAHASIA
git checkout "$(cat ~/uudp-versi-lama.txt)"
php8.6 $(command -v composer) install --no-dev
sudo -u www-data php8.6 artisan config:clear
sudo -u www-data php8.6 artisan view:clear
sudo systemctl reload php8.6-fpm
sudo supervisorctl restart uudp-queue
# ulangi pengecekan di langkah 6, lalu:
sudo -u www-data php8.6 artisan up
```

- **Jangan** jalankan `migrate:rollback`, karena bisa menghapus kolom beserta isinya.
- **Restore database hanya kalau datanya rusak.** Transaksi yang masuk setelah backup akan hilang.
- Cari penyebabnya, perbaiki, lalu mulai lagi dari langkah 1.

## Kembali ke Laravel 5.8

Versi sebelum upgrade (`4ce7276`) hanya jalan di PHP 7.4. Kalau rollback sampai ke versi itu, selain langkah di atas:

- jalankan `composer install` dan `artisan` dengan `php7.4`;
- kembalikan `fastcgi_pass` di NGINX ke `unix:/run/php/php7.4-fpm.sock`, lalu muat ulang NGINX;
- kembalikan `php8.6` ke `php7.4` di cron `uudp`.

Upgrade ini tidak mengubah database, jadi database tidak perlu dikembalikan. Pengguna hanya perlu login ulang.
