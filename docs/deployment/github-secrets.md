# GitHub Secrets (sekali saja)

GitHub → repository **STOCKWISEE** → **Settings** → **Secrets and variables** → **Actions** → **New repository secret**.
Buat 4 secret ini (nama harus persis sama):

| Nama | Isi |
|---|---|
| `GCP_HOST` | `34.50.121.183` |
| `GCP_SSH_USER` | `github` |
| `GCP_SSH_KEY` | **seluruh isi** file `C:\Users\user\.ssh\stockwise_github_actions` (kunci privat), termasuk baris `-----BEGIN OPENSSH PRIVATE KEY-----` sampai `-----END OPENSSH PRIVATE KEY-----` |
| `GCP_KNOWN_HOSTS` | `34.50.121.183 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDs1tqk1WTjH5uA7vol5FgbkTWiKQtcGku2PLTZZkO6R` |

Membuka kunci privat untuk disalin: klik kanan file → *Open with* → Notepad, `Ctrl+A`, `Ctrl+C`.
Jangan pernah menaruh isi kunci itu di repository, chat, atau e-mail.

Kunci ini **hanya** bisa menjalankan `deploy` / `rollback` / `status` di server (dipaksa oleh `stockwise-gate`),
tidak bisa membuka shell, membaca `.env`, atau perintah lain.

## Environment `production` (opsional: persetujuan sebelum deploy)

Workflow memakai environment bernama `production`. Kalau ingin setiap deploy menunggu klik **Approve**:
Settings → **Environments** → `production` → centang **Required reviewers** → pilih akun Anda.
Tanpa itu, deploy langsung jalan setelah test lulus.

## Mengganti kunci (kalau bocor)

```sh
ssh-keygen -t ed25519 -N "" -C "github-actions@stockwise" -f stockwise_github_actions
```
Di server (lewat SSH Console Google Cloud): ganti baris di `/home/github/.ssh/authorized_keys` dengan isi file
`.pub` yang baru (biarkan awalan `command="/usr/local/bin/stockwise-gate",no-port-forwarding,…`), lalu perbarui secret
`GCP_SSH_KEY` di GitHub.
