# Rollback

## Otomatis

Kalau health check gagal setelah deploy (`/up`, `/login`, atau query database), skrip server langsung kembali ke
release sebelumnya. Di GitHub Actions job **Deploy** berwarna merah dengan pesan `deploy of … failed`.

## Manual — kembali ke release sebelumnya

Cara 1 (tanpa membuka server): **revert** commit yang bermasalah, lalu push ke `main`:
```sh
git revert <commit>
git push origin main
```

Cara 2 (langsung, beberapa detik): Google Cloud Console → Compute Engine → VM `stockwise` → **SSH**, lalu:
```sh
sudo stockwise-release status      # release yang aktif dan yang disimpan
sudo stockwise-release rollback    # pindah ke release sebelum yang aktif (+ health check)
```
Rollback hanya mengganti **kode**. Database tidak diubah.

## Database (hanya jika sebuah migration merusak data)

Setiap deploy membuat backup dulu: `/var/backups/stockwise/predeploy_<waktu>_<commit>.dump`.
Memulihkan ke database baru dulu (aman), periksa, baru tukar:

```sh
sudo -u postgres createdb -T template0 -E UTF8 --locale-provider=icu --icu-locale=und --locale=C -O stockwise stockwise_restore
sudo -u postgres pg_restore -d stockwise_restore --no-owner --role=stockwise /var/backups/stockwise/predeploy_….dump
# periksa isinya, lalu (aplikasi berhenti sebentar):
sudo systemctl stop php8.4-fpm
sudo -u postgres psql -c "ALTER DATABASE stockwise RENAME TO stockwise_broken" -c "ALTER DATABASE stockwise_restore RENAME TO stockwise"
sudo systemctl start php8.4-fpm
```
`stockwise_broken` disimpan sampai yakin, baru dihapus.
