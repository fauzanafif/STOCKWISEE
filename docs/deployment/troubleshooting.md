# Troubleshooting

Membuka server: Google Cloud Console → project **STOCKWISE** → Compute Engine → VM `stockwise` → tombol **SSH**.
(Kalau daftar VM kosong: pilih project **STOCKWISE** di bagian atas halaman Console.)

| Gejala | Penyebab / tindakan |
|---|---|
| Job **Backend tests** merah | Ada test gagal. Buka log job, perbaiki di `development`, push lagi. Tidak ada yang dipasang. |
| Job **Frontend** merah | Typecheck / test / build gagal. Sama: tidak ada yang dipasang. |
| Deploy: `Permission denied (publickey)` | Secret `GCP_SSH_KEY` salah / terpotong. Salin ulang seluruh isi kunci privat. |
| Deploy: `Host key verification failed` | Secret `GCP_KNOWN_HOSTS` salah (lihat [github-secrets.md](github-secrets.md)). |
| Deploy: `pending migrations, not run without approval` | Ada migration baru. Kalau memang disetujui: commit dengan `[migrate]` atau *Run workflow* + centang migrate. |
| Deploy: `another deploy is running` | Deploy sebelumnya belum selesai. Tunggu, jalankan ulang job. |
| Deploy: `health check failed: back to …` | Versi baru error; server sudah kembali ke versi lama. Lihat log Laravel (di bawah). |
| Situs 502 Bad Gateway | `sudo systemctl status php8.4-fpm` → `sudo systemctl restart php8.4-fpm` |
| Situs tidak terbuka sama sekali | VM mati? Console → VM → **Start**. Atau `sudo systemctl status nginx` |
| PDF Kartu Stok gagal | `google-chrome-stable --version` di server; setelan `STOCKWISE_CHROME_PATH` di `shared/.env` |
| Disk penuh | `df -h /` ; backup lama di `/var/backups/stockwise`, release lama dibersihkan otomatis (5 disimpan) |

## Log

```sh
sudo tail -100 /var/www/stockwise/shared/storage/logs/laravel-$(date +%F).log   # aplikasi
sudo tail -50 /var/log/nginx/error.log                                          # Nginx
sudo journalctl -u php8.4-fpm -n 50                                             # PHP-FPM
sudo stockwise-release status                                                   # release aktif
```

## Mengubah setelan produksi

`sudo nano /var/www/stockwise/shared/.env`, lalu muat ulang cache:
```sh
cd /var/www/stockwise/current/backend
sudo -u www-data env HOME=/tmp php artisan config:cache
sudo systemctl reload php8.4-fpm
```
