# CurhatinAja

- `frontend/`: HTML, CSS, JavaScript
- `backend/`: API PHP 8 (pdo_mysql, mbstring), skema database, skrip admin

## Menjalankan (XAMPP)
1. Salin folder ini ke `htdocs/curhatinaja`, nyalakan Apache dan MySQL.
2. Buat database `curhatinaja`, impor `backend/database/schema.sql`.
3. Salin `backend/app/config.example.php` menjadi `config.php`, lalu isi.
4. `php backend/bin/admin.php` (ganti password: `php backend/bin/admin.php admin "password-baru"`).
5. Buka `http://localhost/curhatinaja/frontend/` (admin: `frontend/admin.html`).

## Produksi
- Frontend dan backend harus satu domain, dengan HTTPS. Ubah `frontend/config.js` bila letak API berbeda.
- Jangan sajikan `backend/app`, `bin`, `database` ke publik (`.htaccess` hanya berlaku di Apache).
- Pesan tidak terenkripsi ujung-ke-ujung. IP tidak disimpan di database (hanya HMAC sementara untuk rate limit).
