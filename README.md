# STOCKWISE

Inventory Intelligence System untuk PT Surya Inti Gas — gudang, pembelian, produksi dan penjualan dalam satu web.

| Folder | Isi |
|--------|-----|
| [`backend/`](backend/) | REST API + penyaji web — Laravel 13 · PHP 8.4 · PostgreSQL 18 · Sanctum |
| [`frontend/`](frontend/) | SPA — React 19 · Vite · TypeScript · Tailwind · shadcn/ui · TanStack Query |
| [`deploy/cloudrun/`](deploy/cloudrun/) | Google Cloud Run: service / job, konfigurasi container ([`Dockerfile`](Dockerfile) di root) |
| [`docs/`](docs/) | ERD, status flow, RBAC, API spec, calculation engine, modul, laporan per phase, deployment |

## Alur sistem

```text
                 ┌─ stok cukup ─► Delivery Order ─► serah terima (stok −)
Item Request ────┤
(karyawan / SO / └─ stok kurang ─► Purchase Request ─► Orders ─► Purchase Information
 MO)                               ─► Purchase Order ─► Receipt (stok +) ─► Return

Sales Quotation ─► Direktur ─► Sales Information (riwayat harga) ─► link ke customer
                ─► cek PO customer ─► Sales Order ─► Item Request ─► Delivery Order ─► Delivered

BoM ─► Manufacturing Order ─► approval ─► bahan via Item Request ─► produksi
    ─► hasil + sisa bahan via Receipt (sumber MO) ─► DONE        (Disassembly: alur yang sama)

Stock Opname (hitung ─► recount ─► approval ─► posting selisih) · Stock Adjustment (approval ─► posting)
```

Approval umum: **Manager → Direktur**. Semua perubahan stok lewat ledger dalam transaksi DB (lihat
[`backend/CLAUDE.md`](backend/CLAUDE.md)). Status lengkap: [`docs/status-flow.md`](docs/status-flow.md).

## Modul

| Menu | Isi |
|---|---|
| **Dashboard** | Overview, To-Do, Analytics, Custom Dashboards |
| **Tasks** | Important Request (tugas dari atasan), Approval (semua dokumen yang menunggu) |
| **Item Request** | List Request, Delivery Order (dulu NPBG) |
| **Purchase** | Draft / List Purchase Request, Orders, Purchase Order, Receipt, Purchase Information (harga vendor), Return |
| **Manufacturing** | Manufacturing Order, Bills of Materials (BoM membuat N unit), Production History, Disassembly |
| **Sales** | Quotations (SQ), Sales Orders, Sales Information |
| **Inventaris** | Tracking (Lending, Borrow, STPP, Ban Luar, Maintenance, Manufaktur, Bekas), Analisis Safety Stock, Physical Inventory (opname), Stock Adjustment, Kartu Stok |
| **Master Data** | Barang, Jasa, Liquid, Warehouses, Customers, Vendor, Pekerja, Kategori Barang, Data Quality, UOM |
| **Sistem** | Log Aktivitas, Pengaturan (Users, Roles & Permissions, Update Alert, Auto Refresh), Panduan |

Catatan penting:

- **Sales Quotation**: header (Business Unit, Contact Person, Workshop, Pengirim, Terms & Condition, Referensi
  RFQ, dokumen lain) + item tab Barang / Jasa / Liquid. Barang boleh **nama bebas** (admin gudang memilih item
  sebenarnya di Item Request) atau dipilih dari master. **Simpan & Ajukan ke Direktur** langsung masuk Approval;
  SQ yang disetujui tercatat di Sales Information sebagai riwayat penawaran ke customer.
- **Harga**: role Gudang (`admin_gudang`) tidak pernah melihat harga — diputuskan di `App\Support\Prices`.
- **Nomor dokumen**: `DOK/sumber/BULAN-ROMAWI/YY/URUT` (sejak 2026-11-27).
- **Data Accurate** hanya arsip: tabel `accurate_*` dan riwayat sync tidak diperbarui lagi (Sync Agent dihapus
  2026-11-28, kodenya ada di riwayat git).

## Peran

| Role | Tugas utama |
|---|---|
| Super Admin | Akses penuh, kelola user / role, pengaturan |
| Direktur | Approval akhir (Request, PR, DO, PO, MO, SQ, Stock Adjustment), dashboard executive |
| Manager | Approval tahap 1 |
| Gudang (`admin_gudang`) | Master produk, stok, verifikasi & serah terima, Receipt, opname — **tanpa harga** |
| Purchasing | Purchase Information, PO, vendor |
| Sales | SQ, link ke customer, cek PO customer, Sales Order |
| Karyawan | Buat Item Request & pantau statusnya |

Detail hak akses: [`docs/roles-permissions.md`](docs/roles-permissions.md) dan `App\Support\Rbac\Rbac`.

## Server

| | Lokal (kantor) | Google Cloud Run |
|---|---|---|
| Alamat | `http://10.10.20.14:8001` | https://stockwise-1031870546421.asia-southeast2.run.app (project `stockwise-production-2027`) |
| Web | `php artisan serve --port=8001` dari `backend/` (`start-server.bat`) | container ([`Dockerfile`](Dockerfile)): Apache + PHP 8.4 + Chromium |
| Database | PostgreSQL 18 `stockwise` (service `postgresql-x64-18`, port 5432) | Cloud SQL `stockwise-db` (PostgreSQL 18), backup harian 02:00 WIB |
| File upload | `backend/storage/app` | bucket `stockwise-production-2027-files` |
| Deploy | lihat di bawah | push ke `main` → GitHub Actions → Cloud Run ([`deploy/cloudrun/`](deploy/cloudrun/README.md)) |

Cloud Run dibangun 2026-12-14 dengan salinan data PC kantor hari itu. Sampai semua pengguna pindah, PC kantor tetap
server utama — sebelum pindah, salin ulang datanya (lihat [`deploy/cloudrun/README.md`](deploy/cloudrun/README.md)).
VM lama (34.50.121.183) sudah tidak ada.

PostgreSQL dipakai sejak 2026-11-30; database MySQL lama (Laragon) disimpan sebagai rollback —
[`docs/postgresql-setup.md`](docs/postgresql-setup.md). Log: `backend/storage/logs/laravel.log`.

### Deploy perubahan UI (server lokal)

Frontend produksi disajikan Laravel dari `backend/public` (index di-rename `app.html`). Klik-ganda
**`deploy.bat`**, atau:

```bash
cd frontend
npm run build                         # VITE_API_URL harus KOSONG (same-origin) di produksi
cp dist/assets/* ../backend/public/assets/
cp dist/index.html ../backend/public/app.html
```

Lalu refresh browser dengan **Ctrl+F5**. Kalau `VITE_API_URL` diisi, isi **origin saja** (mis. `http://host:8001`),
jangan diakhiri `/api`.

### Deploy perubahan backend (server lokal)

Web berjalan langsung dari `backend/`, jadi file PHP yang disimpan **langsung berlaku**. Selalu: jalankan test,
cek sintaks (`php -l <file>`), dan cek `php artisan migrate:status` dulu. Jalankan migration **satu per satu**:

```bash
php artisan migrate --path=database/migrations/<file>.php --force
```

Jangan `php artisan migrate --force` tanpa `--path` — itu ikut menjalankan migration lain yang sengaja ditunda.

> ⚠️ **Jangan pernah** menjalankan `migrate:fresh` / `db:wipe` / `db:seed` di server — itu menghapus data.
> `RbacSeeder` juga mengembalikan hak akses semua role bawaan ke default.

### Keamanan

- Akun hasil seeder memakai **password bawaan yang tertulis di source code** (`UserSeeder`) — **wajib diganti**
  di produksi (**Ganti Password**, lalu **Pengaturan → Users → Reset password**). Password bawaan ditolak sebagai
  password baru.
- Token login berlaku 12 jam (`STOCKWISE_LOGIN_TOKEN_TTL_HOURS`).
- `backend/.env` tidak pernah di-commit. Di server, `APP_DEBUG=false`.

## Setup development

Prasyarat: PHP 8.4 (+ `bcmath`, `pgsql`, `gd`, `zip`, `intl`), Composer 2, Node 20+, PostgreSQL 18.

```bash
# backend
cd backend
composer install
cp .env.example .env && php artisan key:generate
# isi DB_* di .env (pgsql, db `stockwise`), lalu:
php artisan migrate --seed       # RBAC + akun dev + import master dari Excel (~2-3 menit)
php artisan serve --port=8001    # http://127.0.0.1:8001

# frontend
cd frontend
npm install
cp .env.example .env             # biarkan VITE_API_URL kosong → dev memakai proxy Vite
npm run dev                      # http://127.0.0.1:5173
```

`start-dev.bat` menjalankan backend + Vite sekaligus. Reset cepat tanpa import Excel:
`php artisan migrate:fresh && php artisan db:seed --class=SiteSeeder && php artisan db:seed --class=RbacSeeder && php artisan db:seed --class=UserSeeder`
(development saja).

Akun uji (login pakai username atau email, password di `UserSeeder`): `superadmin`, `bos` (Direktur),
`admingudang`, `adminlapangan`, `purchasing`, `kariawan`, `anakgudang1`, `anakgudang2`, `karyawanbpn`.

## Testing

**Backend** — PostgreSQL `stockwise_test` (lihat `backend/phpunit.xml`; password DB diambil dari environment):

```bash
cd backend
export DB_PASSWORD=...               # password role DB
php artisan test                     # ±590 test
php artisan test --filter=SalesQuotation
composer test:mysql                  # suite yang sama di MySQL stockwise_test
vendor/bin/pint --test               # cek format
```

**Frontend:**

```bash
cd frontend
npm run test        # Vitest
npx tsc -p tsconfig.app.json --noEmit
npm run lint        # oxlint
npm run build       # tsc + vite build -> dist/
npm run e2e         # Playwright (butuh backend ter-seed, development saja)
```

## Git

Branch: `main` (rilis — push otomatis dites dan dipasang ke Cloud Run), `development` (hanya dites),
`feature/*`. Migration di cloud hanya jalan bila pesan commit berisi `[migrate]`.
Jangan `git push --force` tanpa diminta.
