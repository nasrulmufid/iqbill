# Panduan Multi-Instance IQ Bill di Docker (1 Server, Banyak Instance)

Panduan ini menjelaskan arsitektur, isolasi keamanan, cara instalasi, konfigurasi reverse proxy, optimasi resource, dan operasional harian untuk menjalankan **2 atau lebih instance IQ Bill** secara paralel pada **1 server Linux** menggunakan Docker — masing-masing dengan **port berbeda**, **database terpisah**, **Redis terpisah**, **session/cookie terpisah**, dan **WhatsApp (GOWA) terpisah**.

---

## 1. Arsitektur Isolasi Multi-Instance

Setiap instance dijalankan sebagai proyek Docker Compose tersendiri (`COMPOSE_PROJECT_NAME` unik) dengan direktori dan `.env` terpisah (misalnya `/opt/iqbill-cabang1` dan `/opt/iqbill-cabang2`).

```mermaid
flowchart TB
    Internet["Internet / Pelanggan / Admin"] --> Proxy["Reverse Proxy TLS (Nginx / Caddy / NPM / Cloudflare Tunnel)"]

    Proxy -->|"billing1.domain.com -> 127.0.0.1:8081"| Web1["iqbill_cabang1_web (Nginx)"]
    Proxy -->|"billing2.domain.com -> 127.0.0.1:8082"| Web2["iqbill_cabang2_web (Nginx)"]

    subgraph Inst1["Instance 1: iqbill_cabang1 (/opt/iqbill-cabang1)"]
        Web1 --> App1["iqbill_cabang1_app / queue / scheduler"]
        App1 --> DB1[("iqbill_cabang1_db\nMySQL: iqbill_cabang1")]
        App1 --> Redis1[("iqbill_cabang1_redis")]
        App1 --> Gowa1["iqbill_cabang1_gowa\n(127.0.0.1:3001)"]
    end

    subgraph Inst2["Instance 2: iqbill_cabang2 (/opt/iqbill-cabang2)"]
        Web2 --> App2["iqbill_cabang2_app / queue / scheduler"]
        App2 --> DB2[("iqbill_cabang2_db\nMySQL: iqbill_cabang2")]
        App2 --> Redis2[("iqbill_cabang2_redis")]
        App2 --> Gowa2["iqbill_cabang2_gowa\n(127.0.0.1:3002)"]
    end
```

### Mengapa Isolasi Ini Aman & Tidak Saling Bentrok?
1. **Nama Container Unik:** Semua service di [`docker-compose.yml`](../docker-compose.yml) memakai prefix `${COMPOSE_PROJECT_NAME:-iqbill}_*` (mis. `iqbill_cabang1_web` vs `iqbill_cabang2_web`).
2. **Volume & Database Terpisah:** Docker Compose otomatis memberi prefix project ke semua named volume (`iqbill_cabang1_mysql_data`, `iqbill_cabang1_app_storage`, `iqbill_cabang1_gowa_storages`, dst.) sehingga data MySQL, storage backup, dan sesi login WhatsApp tidak pernah tercampur.
3. **Jaringan Docker Terisolasi:** Setiap instance memiliki bridge network internal sendiri (`<project>_db_net` berstatus `internal: true`, `<project>_gowa_net`, `<project>_frontend_net`, `<project>_egress_net`). Nama host internal `db`, `redis`, dan `gowa` hanya dapat di-resolve oleh container di dalam instance yang sama.
4. **Cookie Browser & Cache Terpisah:** Browser **tidak memisahkan cookie berdasarkan port**. Jika 2 instance diakses pada IP sama dengan port berbeda (`http://IP:8081` & `http://IP:8082`), cookie dengan nama sama akan saling menimpa (memicu logout / `419 Page Expired`). Oleh karena itu setiap instance wajib memiliki `SESSION_COOKIE`, `CACHE_PREFIX`, `REDIS_PREFIX`, dan `APP_KEY` yang unik.
5. **Keamanan SSRF & Enkripsi:** Masing-masing instance memiliki `APP_KEY` unik untuk enkripsi kredensial MikroTik/Sumopod/Telegram di database, dan validator host MikroTik memblokir nama container internal multi-instance.

---

## 2. Parameter Wajib Berbeda Antar Instance

| Variabel `.env` | Instance 1 (`iqbill_cabang1`) | Instance 2 (`iqbill_cabang2`) | Keterangan |
| --- | --- | --- | --- |
| `COMPOSE_PROJECT_NAME` | `iqbill_cabang1` | `iqbill_cabang2` | Prefix container, volume, dan network |
| `APP_PORT` | `8081` | `8082` | Port HTTP host yang dipetakan ke container Nginx |
| `APP_HOST_BIND` | `127.0.0.1` *(atau `0.0.0.0`)* | `127.0.0.1` *(atau `0.0.0.0`)* | Gunakan `127.0.0.1` jika memakai Reverse Proxy lokal |
| `APP_URL` | `https://cabang1.isp.com` | `https://cabang2.isp.com` | URL publik (untuk Smart Link, webhook, asset) |
| `APP_KEY` | `base64:<key-acak-1>` | `base64:<key-acak-2>` | **Wajib unik** per instance |
| `DB_DATABASE` | `iqbill_cabang1` | `iqbill_cabang2` | Nama database MySQL |
| `DB_PASSWORD` / `DB_ROOT_PASSWORD` | `<acak-1>` | `<acak-2>` | Password unik per database |
| `REDIS_PASSWORD` | `<acak-1>` | `<acak-2>` | Password unik per Redis |
| `SESSION_COOKIE` | `iqbill_cabang1_session` | `iqbill_cabang2_session` | **Wajib unik** agar tidak bentrok login/CSRF |
| `CACHE_PREFIX` | `iqbill_cabang1_` | `iqbill_cabang2_` | Prefix cache unik |
| `REDIS_PREFIX` | `iqbill_cabang1_database_` | `iqbill_cabang2_database_` | Prefix key Redis unik |
| `GOWA_HOST_PORT` | `3001` | `3002` | Port loopback host (`127.0.0.1`) untuk GOWA |
| `GOWA_DEVICE_ID` | `iqbill_cabang1` | `iqbill_cabang2` | ID slot device WhatsApp |
| `GOWA_BASIC_AUTH_PASSWORD` | `<acak-1>` | `<acak-2>` | Password API GOWA unik |

---

## 3. Cara Instalasi Cepat (Otomatis via `iqbill.sh`)

Script [`iqbill.sh`](../iqbill.sh) sudah mendukung flag `--instance` dan `--dir`, termasuk deteksi bentrok port otomatis serta pembuatan secret, cookie, cache prefix, dan nama database terpisah per instance.

```bash
# 1. Install Instance Pertama (mis. port 8081, GOWA 3001)
sudo bash iqbill.sh install --instance iqbill_cabang1 --dir /opt/iqbill-cabang1

# 2. Install Instance Kedua (otomatis mendeteksi port 8081/3001 terpakai -> saran port kosong berikutnya)
sudo bash iqbill.sh install --instance iqbill_cabang2 --dir /opt/iqbill-cabang2

# 3. Lihat semua instance IQ Bill yang berjalan di server
sudo bash iqbill.sh list

# 4. Cek status detail satu instance
sudo bash iqbill.sh status --instance iqbill_cabang2 --dir /opt/iqbill-cabang2
```

---

## 4. Cara Instalasi Manual dengan Docker Compose

Jika ingin men-deploy manual tanpa `iqbill.sh`:

```bash
# Instance 1
git clone https://github.com/nasrulmufid/iqbill.git /opt/iqbill-cabang1
cd /opt/iqbill-cabang1
cp .env.production.example .env
# Edit .env: set COMPOSE_PROJECT_NAME=iqbill_cabang1, APP_PORT=8081, GOWA_HOST_PORT=3001,
# DB_DATABASE=iqbill_cabang1, SESSION_COOKIE=iqbill_cabang1_session, APP_KEY, password, dll.
chmod 600 .env
docker compose up -d --build

# Instance 2
git clone https://github.com/nasrulmufid/iqbill.git /opt/iqbill-cabang2
cd /opt/iqbill-cabang2
cp .env.production.example .env
# Edit .env: set COMPOSE_PROJECT_NAME=iqbill_cabang2, APP_PORT=8082, GOWA_HOST_PORT=3002,
# DB_DATABASE=iqbill_cabang2, SESSION_COOKIE=iqbill_cabang2_session, APP_KEY, password, dll.
chmod 600 .env
docker compose up -d --build
```

> **Tip Hemat Disk:** Kedua instance secara otomatis berbagi layer BuildKit Docker. Jika keduanya selalu menjalankan versi kode yang sama persis, Anda juga dapat menyetel `APP_IMAGE=iqbill-app:latest` dan `WEB_IMAGE=iqbill-web:latest` di `.env` agar keduanya memakai image hasil build yang sama (cukup `docker compose build` di satu direktori, lalu `docker compose up -d` di direktori lainnya).

---

## 5. Konfigurasi Reverse Proxy (Disarankan untuk Produksi HTTPS)

Setel di `.env` masing-masing instance:
```dotenv
APP_HOST_BIND=127.0.0.1
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=127.0.0.1
```

### Contoh Nginx Host (`/etc/nginx/sites-available/iqbill-multi.conf`)
```nginx
server {
    listen 443 ssl http2;
    server_name cabang1.isp.com;

    ssl_certificate     /etc/letsencrypt/live/cabang1.isp.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/cabang1.isp.com/privkey.pem;

    client_max_body_size 20M;

    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 120s;
    }
}

server {
    listen 443 ssl http2;
    server_name cabang2.isp.com;

    ssl_certificate     /etc/letsencrypt/live/cabang2.isp.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/cabang2.isp.com/privkey.pem;

    client_max_body_size 20M;

    location / {
        proxy_pass http://127.0.0.1:8082;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 120s;
    }
}
```

### Contoh Caddy (`/etc/caddy/Caddyfile`)
```caddyfile
cabang1.isp.com {
    reverse_proxy 127.0.0.1:8081
}

cabang2.isp.com {
    reverse_proxy 127.0.0.1:8082
}
```

---

## 6. Estimasi & Optimasi Resource Server

Setiap instance penuh menjalankan 7 container (`web`, `app`, `queue`, `scheduler`, `db`, `redis`, `gowa`):

| Jumlah Instance | Rekomendasi RAM Minimum | Rekomendasi RAM Ideal | CPU |
| --- | --- | --- | --- |
| 1 Instance | 2 GB | 4 GB | 2 vCPU |
| 2 Instance | 4 GB *(tuning MySQL 64M)* | 6–8 GB | 2–4 vCPU |
| 3–4 Instance | 8 GB *(tuning MySQL 64M)* | 12–16 GB | 4+ vCPU |

### Tuning MySQL untuk VPS RAM Terbatas
Tambahkan di `.env` masing-masing instance agar konsumsi RAM MySQL 8.0 lebih hemat:
```dotenv
MYSQL_INNODB_BUFFER_POOL_SIZE=64M
MYSQL_MAX_CONNECTIONS=60
```

> **Catatan tentang Shared Database/Redis:** Jika RAM server sangat terbatas (mis. 2 GB untuk 2 instance), Anda dapat menonaktifkan container `db`/`redis` di instance kedua dan mengarahkan `DB_HOST` ke MySQL bersama dengan **nama database (`DB_DATABASE`) dan user (`DB_USERNAME`) berbeda**, serta `REDIS_DB=2`, `REDIS_CACHE_DB=3`, `CACHE_PREFIX=iqbill_cabang2_`, `REDIS_PREFIX=iqbill_cabang2_database_`. Namun untuk keamanan dan ketahanan isolasi terbaik di produksi, **1 stack terisolasi per instance** (pola default) tetap sangat direkomendasikan.

---

## 7. Checklist Operasional & Keamanan Multi-Instance

- [ ] **Webhook Payment Gateway (Sumopod):** Daftarkan endpoint terpisah untuk tiap instance (`https://cabang1.isp.com/api/webhooks/sumopod` dan `https://cabang2.isp.com/api/webhooks/sumopod`) dengan API Key / Signing Secret masing-masing.
- [ ] **WhatsApp (GOWA):** Pair nomor WhatsApp masing-masing instance di menu **WhatsApp → Go-WhatsApp Device** (setiap instance punya container GOWA dan sesi WA sendiri).
- [ ] **MikroTik Router:** Pastikan router MikroTik / pool pelanggan tidak dikelola ganda oleh dua instance sekaligus agar sinkronisasi PPPoE dan isolir tidak saling menimpa.
- [ ] **Auto-Backup Telegram:** Setel **Company Name** yang berbeda pada tiap instance (mis. `IQNet Cabang 1` & `IQNet Cabang 2`) agar caption file backup terenkripsi di Telegram mudah dibedakan, dan simpan passphrase masing-masing instance secara terpisah.
- [ ] **Update & Uninstall Aman:** Jalankan update/uninstall selalu dari direktori instance terkait atau dengan flag `--instance` dan `--dir`:
  ```bash
  # Update hanya instance 2
  cd /opt/iqbill-cabang2 && git pull && docker compose up -d --build

  # Uninstall hanya instance 2 (tidak mengganggu instance 1)
  sudo bash /opt/iqbill-cabang2/iqbill.sh uninstall --instance iqbill_cabang2 --dir /opt/iqbill-cabang2
  ```
