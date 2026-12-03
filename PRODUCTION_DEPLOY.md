# ZATLAN — Production Server Guide

Server တစ်လုံးနဲ့ စတင်ပြီး အလုပ်များလာရင် **Worker server** ကို ထပ်တိုးရုံသာ လုပ်ရမည် (code ပြင်ရန် မလို)။

```
Server 1 (စတင်ချိန်)                               Server 2, 3 … (လိုအပ်မှ)
┌─────────────────────────────────────────┐       ┌───────────────────────────────┐
│ Nginx + PHP-FPM (website)               │       │ Worker သီးသန့် (ဗီဒီယို ထုတ်)  │
│ MySQL 8 (data + job queue)              │◄──────┤ MEDIA_WORKER_QUEUES=media     │
│ Redis (session + cache)                 │       └───────────────────────────────┘
│ Cron (scheduler)                        │
│ Supervisor: Light Worker + Worker ×N    │        ဖိုင်အားလုံး → Cloudflare R2
└─────────────────────────────────────────┘        AI → Google Gemini (paid tier)
```

---

## 1. Server

| | အနည်းဆုံး (စတင်ချိန်) |
|---|---|
| OS | Ubuntu 22.04 / 24.04 LTS |
| CPU / RAM | 4–8 vCPU / 8–16 GB (ဗီဒီယို render က CPU အဓိက စားသည်) |
| Disk | SSD 100 GB+ (render ယာယီဖိုင် + YouTube import cache ≈ 30 GB; ဖိုင်အပြီးများ R2 တွင်) |
| Location | Singapore (မြန်မာနှင့် နီး) |

Install လုပ်ရန်:

- PHP 8.3 + FPM + extensions: `bcmath curl exif fileinfo gd intl mbstring pdo_mysql zip redis` (`proc_open` ပိတ်မထားရ)
- Composer 2 · Node.js ≥ 22.16 · MySQL 8 (utf8mb4) · **Redis** · Nginx · Supervisor · Certbot (HTTPS)
- **ffmpeg + ffprobe** — `rubberband` filter ပါသော build ကို သုံးပါ (`ffmpeg -filters | grep rubberband` ဖြင့် စစ်) — အသံအမြန်နှုန်း ညှိရာတွင် အသံအနိမ့်အမြင့် မပြောင်းစေရန်
- **yt-dlp** (YouTube / archive.org import)
- **Background music separation** ("Keep background music & effects") — code တင်ပြီးနောက် worker server တိုင်းတွင်:
  `sudo bash deploy/install-separator.sh /var/www/ai_media` → ပြသော `MEDIA_SEPARATION_PYTHON=...` ကို `.env` ထဲ ထည့် →
  `php artisan config:cache && supervisorctl restart all` → Admin → API Keys & Models → **Recheck readiness**

Git ထဲ မပါသော ဖိုင် — သီးခြား ကူးတင်ပါ: `storage/app/bin/fonts/` (Padauk စသော subtitle font များ)

---

## 2. Code တင်ခြင်း

```bash
cd /var/www
git clone https://github.com/linnkhantpaing/ai_media.git
cd ai_media
git checkout v2_zin            # production branch (merge ပြီးပါက main)

composer install --no-dev --optimize-autoloader
npm ci && npm run build

cp .env.example .env
php artisan key:generate       # ပထမဆုံးအကြိမ်သာ — နောက်ပိုင်း APP_KEY မပြောင်းရ

chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwx storage bootstrap/cache
```

---

## 3. `.env` (production)

```dotenv
APP_NAME=ZATLAN
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zatlan
DB_USERNAME=zatlan
DB_PASSWORD=strong-password

# Website အမြန် — session/cache ကို Redis ပေါ်
SESSION_DRIVER=redis
SESSION_ENCRYPT=true
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=strong-password
REDIS_PORT=6379

# Job queue ကို MySQL ပေါ်မှာပဲ ထားပါ (Redis မပြောင်းပါနှင့် — admin monitor များ MySQL queue ကို ဖတ်သည်)
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=1860

# ဖိုင်အားလုံး R2 ပေါ် (server ထပ်တိုးရန် မဖြစ်မနေ)
MEDIA_DISK=r2
R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
R2_BUCKET=
R2_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
R2_PREFIX=production

FFMPEG_PATH=/usr/bin/ffmpeg
FFPROBE_PATH=/usr/bin/ffprobe
YTDLP_PATH=/usr/local/bin/yt-dlp
MEDIA_NODE_BINARY=/usr/bin/node

# Platform တစ်ခုလုံး၏ အမြင့်ဆုံး ကန့်သတ်ချက် (plan များက ဤထက် မကျော်နိုင်)
MEDIA_MAX_UPLOAD_BYTES=2147483648        # 2 GB
MEDIA_MAX_DURATION_SECONDS=7200          # 2 နာရီ (ဇာတ်ကားရှည်အတွက်)

MEDIA_STUDIO_TESTING=false               # true ထားလျှင် plan limit များ ကျော်သွားမည်
MEDIA_WORKER_QUEUES=media-inspect,media  # Server 1 = ဤအတိုင်း
```

> Mail (SMTP) နှင့် Gemini key ကို `.env` တွင် မထည့်ဘဲ Admin Panel မှ ထည့်ပါ (အပိုင်း ၉)။

---

## 4. Database + cache

```bash
php artisan migrate --force
php artisan app:create-owner admin@your-domain.com    # Admin account
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache
```

MySQL / Redis ကို `127.0.0.1` (သို့) private network တွင်သာ နားထောင်စေပါ — internet ကို မဖွင့်ရ။

---

## 5. Nginx + PHP

Nginx (server block အတွင်း):

```nginx
root /var/www/ai_media/public;
client_max_body_size 32m;          # upload ကို 4 MB chunk များဖြင့် ပို့သည်
fastcgi_read_timeout 120s;
```

`php.ini` (FPM):

```ini
upload_max_filesize = 32M
post_max_size = 32M
memory_limit = 512M
max_execution_time = 120
```

PHP-FPM pool (`www.conf`) — RAM 8 GB ဆိုလျှင် စတင်တန်ဖိုး:

```ini
pm = dynamic
pm.max_children = 30
pm.start_servers = 6
pm.min_spare_servers = 4
pm.max_spare_servers = 10
```

HTTPS: `certbot --nginx -d your-domain.com`

Firewall: `ufw allow 22,80,443/tcp && ufw enable`

---

## 6. Workers (Supervisor)

`/etc/supervisor/conf.d/zatlan.conf`

```ini
; ဗီဒီယို ထုတ်သည့် worker များ — numprocs = CPU core ၂ ခုလျှင် ၁ ခု ခန့်
[program:zatlan-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/ai_media/artisan media:work --name="Worker %(process_num)02d"
numprocs=2
directory=/var/www/ai_media
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
stdout_logfile=/var/www/ai_media/storage/logs/media-worker.log
redirect_stderr=true

; Upload စစ်ခြင်း + mail ပို့ခြင်း (ပေါ့ပါးသော အလုပ်) — ဗီဒီယိုရှည် render နေလည်း မစောင့်ရစေရန်
[program:zatlan-light]
command=php /var/www/ai_media/artisan media:work --name="Light Worker" --queues=media-inspect
directory=/var/www/ai_media
user=www-data
autostart=true
autorestart=true
stopwaitsecs=600
stdout_logfile=/var/www/ai_media/storage/logs/media-worker.log
redirect_stderr=true
```

```bash
supervisorctl reread && supervisorctl update
supervisorctl status
```

Worker တစ်ခုစီ နာမည် မတူရ (`%(process_num)02d` က အလိုအလျောက် ခွဲပေးသည်)။

---

## 7. Scheduler (cron) — Server 1 တစ်လုံးတည်းတွင်သာ

```cron
* * * * * php /var/www/ai_media/artisan schedule:run >> /dev/null 2>&1
```

---

## 8. Backup (မဖြစ်မနေ)

- **MySQL** — နေ့စဉ် dump လုပ်ပြီး server အပြင်ဘက် (R2 bucket သီးသန့် / အခြား storage) သို့ ပို့ပါ၊ ၁၄ ရက်စာ ထားပါ:
  ```cron
  30 3 * * * mysqldump --single-transaction zatlan | gzip > /backup/zatlan-$(date +\%F).sql.gz
  ```
- **`.env`** — လုံခြုံသောနေရာတွင် မိတ္တူ (APP_KEY ပျောက်လျှင် encrypt လုပ်ထားသော setting/key များ ပြန်ဖတ်မရ)
- ဗီဒီယိုဖိုင်များ R2 တွင် ရှိပြီးသား (retention ဖြင့် အလိုအလျောက် ရှင်းသည်)

---

## 9. Admin Panel setting (`https://your-domain.com/admin/login`)

1. **General Settings** — name, logo, timezone, support email
2. **General Settings → SMTP** — ဖွင့်ပြီး test mail ပို့ပါ (Amazon SES / Brevo / Mailgun)
3. **API Keys & Models** — Gemini key (**paid tier**), text model, speech (TTS) model → **Test**
   - **Advanced → Text / Speech requests per minute** — Google AI Studio → *Rate limits* တွင် ပြသော RPM ထက် နည်းနည်း နိမ့်အောင် ထည့်ပါ (Google limit မထိအောင် request များကို ခြားပို့ပေးသည်)
4. **Storage & Retention** — R2 စစ်ပြီး Automatic cleanup ဖွင့်ပါ
5. **Payment Configuration** — account / QR / currency
6. **System Project Defaults**
7. **Packages**
   - **Free Trial** (ကုန်ကျစရိတ် ထိန်းရန်): မိနစ် 15–30 · ဗီဒီယို အရှည်ဆုံး 5 မိနစ် · upload ≤ 500 MB · resolution 720p · concurrency 1 · queue 1–2 · storage 1 GB · watermark ✅
   - **YouTube link imports per day** — Free 3 · Paid 20 ခန့် (ဗလာ = အကန့်အသတ်မရှိ · 0 = မပေး)
   - **Paid plans** — workflow တိုင်း (Shorts Maker အပါအဝင်) ဖွင့်/ပိတ်နှင့် မိနစ် သတ်မှတ်ပါ
   - **Advanced → Brand & posting** (Paid plan များတွင် ✅ — package အဟောင်းများတွင် မူလ ပိတ်ထားသည်):
     **Own logo on videos (Brand Kit)** · **Post captions & thumbnail maker** · **Background Music**
   - **Top-up**
8. **Reports → AI & Storage Costs → Prices & Rates** — token စျေး၊ R2 စျေး၊ USD→MMK, THB→MMK
9. **Settings → Media Library** — YouTube Data API v3 key → Test connection
10. **Settings → Media Library → YouTube downloads** — YouTube က server ကို မပိတ်ဆို့စေရန် (default တန်ဖိုးများ အဆင်ပြေသည်):
    တစ်နာရီ download 30 · download ကြား 20 စက္ကန့် · bot စစ်ဆေးမှု ဆက်တိုက် 3 ကြိမ်ဆိုလျှင် 45 မိနစ် ရပ် · cache 7 ရက် / 30 GB
    (ရပ်သွားလျှင် Admin notification ရောက်ပြီး ဤနေရာမှ **Resume now** နှိပ်နိုင်သည်)
11. **Settings → Background Music** — သုံးခွင့်ရှိသော (royalty-free) တေးဂီတ ဖိုင်များ တင်ပါ (ခံစားချက် အမျိုးအစားအလိုက် ၂–၃ ပုဒ်စီ)။
    ဖိုင်တိုင်းကို MP3 / အသံကျယ်မှု တူညီအောင် အလိုအလျောက် ပြောင်းပြီး R2 တွင် သိမ်းသည်

---

## 10. စစ်ဆေးရန်

```bash
php artisan about
php artisan media:provider-check --speech
php artisan media:storage-check --write
php artisan schedule:list
supervisorctl status
ffmpeg -hide_banner -filters | grep -E "rubberband|deesser|ebur128|gradients|zoompan|anoisesrc|vignette"   # End card templates အတွက် gradients/zoompan/anoisesrc/vignette (ffmpeg 5+ ကို အကြံပြု)
```

Admin → Operations → **Scheduled Tasks** တွင် Scheduler နှင့် Media worker 🟢 ဖြစ်ရမည်။
Admin → **Worker Health** တွင် worker အားလုံး online ဖြစ်ရမည်။

---

## 11. Code update တင်တိုင်း

```bash
cd /var/www/ai_media
php artisan down
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache
supervisorctl restart all
php artisan up
```

Worker server ရှိလျှင် ထို server များတွင်လည်း `git pull`, `composer install`, `config:cache`, `supervisorctl restart all` လုပ်ပါ (code version တူရမည်)။

---

## 12. Server ထပ်တိုးခြင်း (code ပြင်ရန် မလို)

**ဘယ်အချိန်:** Admin → Job Monitor / Worker Health တွင် peak အချိန် **တန်းစီ စောင့်ချိန် > ၁၀ မိနစ်** (သို့) **CPU > 80%** အမြဲ ဖြစ်နေလျှင်။

Worker server အသစ်တွင်:

1. အပိုင်း ၁ အတိုင်း PHP, ffmpeg, yt-dlp, fonts install (Nginx / MySQL / Redis မလို)
2. Code clone (version တူ) + `composer install --no-dev`
3. `.env` ကို Server 1 မှ ကူးပြီး ပြောင်းရန်:
   ```dotenv
   DB_HOST=<server-1-private-ip>
   REDIS_HOST=<server-1-private-ip>
   MEDIA_WORKER_QUEUES=media
   ```
4. Supervisor တွင် `zatlan-worker` program သာ ထည့်ပါ (`zatlan-light` မလို၊ **cron မထည့်ရ**)
5. Server 1 တွင် MySQL (3306) / Redis (6379) ကို worker server ၏ private IP မှသာ ဝင်ခွင့်ပေးပါ

အလုပ်နည်းသွားလျှင် worker server ကို ပိတ်နိုင်သည် (နာရီအလိုက် ငွေပေးရသော provider ဆိုလျှင် ငွေ သက်သာ)။

---

## 13. နေ့စဉ် ကြည့်ရန်

- Admin → Notifications (worker ရပ်ခြင်း၊ job fail၊ scheduler ရပ်ခြင်း)
- Disk အသုံး (`df -h`) — 80% ကျော်လျှင် စစ်ပါ
- Log: `storage/logs/laravel.log`, `storage/logs/media-worker.log`
- Google AI Studio → Usage (quota / ငွေ)

---

## 14. Public မချမီ checklist

- [ ] Gemini **paid tier** + Admin တွင် RPM ထည့်ပြီး
- [ ] AI အစစ်ဖြင့် end-to-end စမ်းပြီး — Long Movie, Translate, Subtitles, Shorts Maker, Media Library, Voice (style / polish / retake)
- [ ] Load test (user အများ တစ်ပြိုင်နက်) — worker ၁ ခု တစ်နာရီ ဗီဒီယို ဘယ်နှခု ထုတ်နိုင်သည် တိုင်းပြီး
- [ ] Free Trial / Paid package limit များ သတ်မှတ်ပြီး
- [ ] Brand Kit logo ဖြင့် export တစ်ခု (ထောင့် / အလယ် / ရွေ့နေမည်)၊ outro card၊ background music၊ post caption (Gemini အစစ်)၊ thumbnail download စမ်းပြီး
- [ ] SMTP test mail အောင်မြင်
- [ ] Backup cron + restore တစ်ကြိမ် စမ်းပြီး
- [ ] HTTPS, firewall, `APP_DEBUG=false`, `MEDIA_STUDIO_TESTING=false`
- [ ] Terms of Service / Privacy Policy
