# 12-laboratoriya ishi

## Laravel frameworkida web-ilovalar monitoringini tashkil etish va sun’iy intellekt yordamida optimallashtirish

**“O‘qituvchi portfoliosi” loyihasini lokal kompyuterda ishga tushirish bo‘yicha yo‘riqnoma**

Telescope orqali alohida HTTP va SQL so‘rovlari tahlil qilinadi. Administrator **Tizim holati (System Health)** bo‘limida xizmatlar holatini kuzatadi. Masofadan monitoring qilish uchun Nightwatch, ogohlantirishlar uchun elektron pochta alohida sozlanadi.

[O‘rnatish](#setup) · [Ishga tushirish](#run) · [Monitoring](#monitor) · [Xabarnomalar](#mail) · [Natijalarni baholash](#measure) · [Muammolar](#help)

<a id="setup"></a>
## 1. Loyihani tayyorlash

Buyruqlar Windows PowerShell uchun berilgan. Laboratoriyada Laravel 13.35, PHP 8.4 va MySQL ishlatilgan. Paketlarning aniq talablari `composer.json` va `composer.lock` fayllarida belgilanadi.

1. Kompyuterga PHP, Composer 2 va MySQL 8 o‘rnatiladi. PHP uchun `pdo_mysql`, SQLite testlari uchun `pdo_sqlite` kengaytmalari yoqiladi.
2. GitHub sahifasidan **Code → Download ZIP** tanlanadi. Arxiv ochilib, ichida `artisan` va `composer.json` joylashgan katalog Visual Studio Code’da ochiladi.
3. MySQL serveri ishga tushiriladi. **Terminal → New Terminal** orqali loyiha katalogida quyidagi buyruqlar bajariladi.

```powershell
php -v
composer --version
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
composer install
composer check-platform-reqs
```

Telescope uchun ishlab chiqish paketlari ham kerak. Shu sababli `composer install` buyrug‘i `--no-dev` parametrisiz bajariladi.

**Faqat yangi nusxada**, `APP_KEY` bo‘sh bo‘lsa, ilova kaliti yaratiladi. Mavjud loyiha kaliti saqlanadi.

```powershell
php artisan key:generate
```

### Ma’lumotlar bazasi

MySQL boshqaruv dasturida laboratoriya uchun alohida bo‘sh baza yaratiladi.

```sql
CREATE DATABASE portfolio_lab12 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Loyiha katalogidagi `.env` faylida quyidagi parametrlar tahrirlanadi. Mavjud kalitlar takroran qo‘shilmaydi. MySQL manzili, porti, foydalanuvchi nomi va paroli lokal serverga moslanadi.

```dotenv
APP_ENV=local
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=portfolio_lab12
DB_USERNAME=your_mysql_user
DB_PASSWORD=your_mysql_password
CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database
NIGHTWATCH_ENABLED=false
SYSTEM_HEALTH_NOTIFICATIONS_ENABLED=false
```

Masalan, Open Server Panel ishlatilganda `DB_HOST` qiymati serverda ko‘rsatilgan manzilga mos bo‘lishi kerak. Haqiqiy `.env`, parollar, tokenlar va shaxsiy hujjatlar GitHub’ga yuklanmaydi.

```powershell
php artisan config:clear
php artisan env
php artisan migrate
php artisan migrate:status
```

Muhit `local`, baza esa aynan laboratoriya uchun ajratilganiga ishonch hosil qiling. Avvalgi laboratoriya bazasi kerak bo‘lsa, uning nusxasi bilan ishlang. Mavjud ma’lumotlarni saqlash uchun `migrate:fresh` va `migrate:refresh` buyruqlarini ishlatmang.

- Ommaviy rasmlar uchun `public/storage` bog‘lanishi mavjud bo‘lmasa, `php artisan storage:link` bajariladi. Himoyalangan hujjatlar katalogi ommaga ochilmaydi.
- Shablonlarda `@vite` ishlatilgan va tayyor resurslar mavjud bo‘lmasa, Node.js va npm yordamida `npm install`, so‘ng `npm run build` bajariladi.
- Migratsiyalar jadval tuzilmasini yaratadi. Sahifalarni taqqoslash uchun bir xil namunaviy yozuvlar tayyorlanadi. Haqiqiy foydalanuvchilarning ma’lumotlari ishlatilmaydi.

<a id="run"></a>
## 2. Web-server va fon vazifalarini ishga tushirish

Har bir jarayon uchun VS Code’da alohida terminal ochiladi. Jarayonlar ishlayotgan terminallar ochiq qoldiriladi. Ularni to‘xtatish uchun `Ctrl+C` bosiladi.

| Terminal | Buyruq | Vazifasi |
|---|---|---|
| 1 | `php artisan serve` | Lokal web-serverni ishga tushirish |
| 2 | `php artisan schedule:work` | Rejalashtirilgan tekshiruvlarni bajarish |
| 3 | `php artisan queue:work` | Navbatdagi fon vazifalarini bajarish |

Agar server ishga tushganda `Chatbot queue worker started` yozuvi chiqsa, avtomatik ishchi qaysi navbatni kuzatishini tekshiring. System Health nazorat vazifasi boshqa navbatga yuborilsa, o‘sha navbatga ham ishchi kerak bo‘ladi. Bir xil navbat uchun ortiqcha ishchi ishga tushirish shart emas.

| Sahifa | Standart lokal manzil |
|---|---|
| Bosh sahifa | [http://127.0.0.1:8000](http://127.0.0.1:8000) |
| Administrator kirishi | [http://127.0.0.1:8000/login](http://127.0.0.1:8000/login) |
| Tizim holati | [http://127.0.0.1:8000/admin/system-health](http://127.0.0.1:8000/admin/system-health) |
| Laravel Telescope | [http://127.0.0.1:8000/telescope](http://127.0.0.1:8000/telescope) |

**Administrator hisobi.** Tizim holatini ko‘rish uchun faol administrator hisobi kerak. Yangi bazada administrator mavjud bo‘lmasa, 6-laboratoriya ishida bayon etilgan administrator yaratish tartibi qo‘llanadi. Oddiy ro‘yxatdan o‘tish administrator huquqini bermaydi.

<a id="monitor"></a>
## 3. Lokal monitoringni tekshirish

### Laravel Telescope

1. Brauzerda mehmon sifatida `/`, `/publications`, `/students` va `/teaching` sahifalarini oching.
2. Telescope panelidagi **Requests** bo‘limidan kerakli `GET` so‘rovini tanlang. Sahifa manzili va vaqtini tekshiring.
3. HTTP javob vaqtini, **Queries** bo‘limidagi SQL so‘rovlari sonini va ularning jami vaqtini yozib oling. Sahifadan alohida yuboriladigan statistika API so‘rovini HTML so‘roviga qo‘shmang.

Maxfiylik filtri SQL andozalarini guruhlash uchun kerakli maydonlarni yashirgan bo‘lsa, Telescope turli so‘rovlarni takroriy deb ko‘rsatishi mumkin. Bunday holatda faqat takrorlar soniga qarab kodni o‘zgartirmang.

### System Health

Administrator panelidan **Tizim holati** bo‘limini oching. Rejalashtirilgan vazifalarni ko‘rish uchun alohida terminalda quyidagi buyruq bajariladi.

```powershell
php artisan schedule:list
```

Dastlabki tekshiruv uchun besh daqiqagacha kutish talab qilinishi mumkin. Paneldagi oxirgi tekshiruv vaqtiga e’tibor bering. Yangi o‘rnatilgan tizimda 24 soatlik diagramma asta-sekin to‘ldiriladi. Tashqi xizmatga hali murojaat qilinmagan bo‘lsa, `Unknown` holati ko‘rinishi mumkin.

### Laravel Nightwatch orqali masofadan kuzatish

Faqat lokal kuzatuv uchun `NIGHTWATCH_ENABLED=false` holati saqlanadi. Bulutli monitoringni sinash uchun quyidagi amallar bajariladi.

1. [Laravel Nightwatch](https://nightwatch.laravel.com) xizmatida hisob va tashkilot yarating. **New Application** orqali ilova hamda lokal muhitni ro‘yxatdan o‘tkazing.
2. Sinov ma’lumotlaridan foydalaning. Maxfiy maydonlar va tashqi API manzillaridagi kalitlarni yashirish filtrlari ishlashini tekshiring.
3. Tanlangan muhit tokenini faqat lokal `.env` fayliga kiriting.

```dotenv
NIGHTWATCH_ENABLED=true
NIGHTWATCH_TOKEN=your_environment_token
```

4. `php artisan config:clear` buyrug‘ini bajaring. Ishlab turgan server va fon jarayonlarini yangi sozlamalar bilan qayta ishga tushiring.
5. Alohida terminalda `php artisan nightwatch:agent` buyrug‘ini bajaring. Boshqa terminalda `php artisan nightwatch:status` orqali agent ulanishlarni qabul qilayotganini tekshiring.
6. Bir nechta ommaviy sahifani oching. Bir necha daqiqadan so‘ng Nightwatch panelida tanlangan muhitga tegishli so‘rovlar paydo bo‘lganini tekshiring.

<a id="mail"></a>
## 4. Administratorga elektron xabarnoma yuborish

Elektron pochta uchun avval sozlangan `MAIL_*` parametrlaridan foydalaniladi. Yangi nusxada pochta xizmatining SMTP sozlamalari kiritiladi. `MAIL_MAILER=log` holatida xat pochta qutisiga yetkazilmaydi.

Quyidagi to‘rtta parametr `.env.example` faylidan `.env` fayliga ko‘chiriladi. `admin@example.com` o‘rniga sinov xatini qabul qiluvchi manzil yoziladi.

```dotenv
SYSTEM_HEALTH_NOTIFICATIONS_ENABLED=true
SYSTEM_HEALTH_ADMIN_EMAIL=admin@example.com
SYSTEM_HEALTH_REPEAT_MINUTES=60
SYSTEM_HEALTH_NOTIFICATION_LOCALE=uz
```

```powershell
php artisan config:clear
php artisan system-health:test-notification
```

Ikkinchi buyruq ko‘rsatilgan manzilga sinov xatini yuboradi. Xat mazmuni va panelga havola tekshiriladi. Avtomatik tekshiruvlar yangi sozlamalarni olishi uchun ishlab turgan Scheduler va Queue jarayonlari qayta ishga tushiriladi. Bir xil nosozlik bo‘yicha takroriy xabarnoma oralig‘i 60 daqiqa. Til uchun `uz` yoki `en` tanlanadi.

> Server yoki Scheduler butunlay to‘xtasa, ichki ogohlantirish ham ishlamay qolishi mumkin. Tizimning tashqaridan ochilishini mustaqil kuzatuv xizmati bilan tekshirish tavsiya etiladi.

<a id="measure"></a>
## 5. Optimallashtirish va natijalarni baholash

1. O‘zgarishdan oldin kod nusxasini saqlang. Bir xil ma’lumotlar, mehmon sessiyasi va kesh holatida har bir sahifani dastlab bir marta oching. Keyingi beshta murojaatni o‘lchang.
2. Telescope natijalaridan foydalanib, sun’iy intellekt agentiga aniqlangan muammoni tahlil qildiring. Agentga maxfiy jurnal yozuvlari yoki tokenlarni bermang.
3. O‘zgarishdan keyin monitoring sozlamalarini saqlagan holda o‘lchovlarni takrorlang. Har ikki holat uchun o‘rtacha qiymatlarni jadvalga kiriting.

| Sahifa | HTTP oldin (ms) | HTTP keyin (ms) | SQL soni oldin / keyin | Jami SQL vaqti oldin / keyin (ms) | Vaqt qisqarishi (%) |
|---|---:|---:|---:|---:|---:|
| Home | | | | | |
| Publications | | | | | |
| Students | | | | | |
| Teaching | | | | | |

**Vaqt qisqarishi (%) = (dastlabki vaqt − yakuniy vaqt) / dastlabki vaqt × 100.** Dastlabki vaqt noldan katta bo‘lishi kerak. Manfiy natija javob vaqti ortganini bildiradi.

Telescope’dagi HTTP vaqti brauzerda barcha rasmlar yuklanguncha o‘tgan vaqtni qamramaydi. System Health yangi besh daqiqalik intervalni boshlaganda qo‘shimcha SQL amallari bajarilishi mumkin. Oldingi kod nusxasi mavjud bo‘lmasa, joriy o‘lchovlar keyingi tajriba uchun boshlang‘ich natija sifatida saqlanadi.

### Avtomatlashtirilgan testlar

`phpunit.xml` va mavjud bo‘lsa `.env.testing` tekshiriladi. Testlar uchun muhit `testing`, baza `sqlite` va `:memory:` yoki alohida sinov bazasi bo‘lishi kerak. Test muhitida Nightwatch o‘chiriladi. Haqiqiy pochta va tashqi API o‘rniga sinov vositalari ishlatilishi tekshiriladi.

```powershell
php artisan config:clear
php artisan test --compact
```

MySQL `FULLTEXT` testi alohida bo‘sh `publication_index_test` bazasini talab qiladi. `PUBLICATION_TEST_MYSQL_PORT` sozlanmasa, bu test o‘tkazib yuborilishi mumkin. Test faylida ko‘rsatilgan ulanish parametrlarini faqat ajratilgan sinov serveriga moslang. O‘tkazib yuborilgan testni muvaffaqiyatli testlar soniga qo‘shmang.

<a id="help"></a>
## 6. Tez-tez uchraydigan muammolar

| Holat | Tekshirish va yechim |
|---|---|
| Telescope ochilganda 404 chiqadi | `php artisan env` va `php artisan route:list --path=telescope` orqali muhit va marshrutlarni tekshiring. Eski loyiha 8000-portni band qilgan bo‘lsa, joriy katalogda `php artisan serve --port=8001` buyrug‘ini bajarib, [8001-portdagi panelni](http://127.0.0.1:8001/telescope) oching. |
| System Health yangilanmaydi | `schedule:list` natijasi, Scheduler terminali, navbat ishchisi va oxirgi tekshiruv vaqtini tekshiring. |
| Nightwatch paneli bo‘sh | Agent holati, token tegishli bo‘lgan muhit va yangi HTTP so‘rovlari mavjudligini tekshiring. |
| Xat kelmadi | Qabul qiluvchi manzil, SMTP sozlamalari, spam papkasi va sinov buyrug‘i natijasini tekshiring. |
| Migratsiyada jadval allaqachon mavjud | Tanlangan baza va `php artisan migrate:status` natijasini solishtiring. Jadvalni o‘chirishdan oldin nomuvofiqlik sababini aniqlang. |

## Rasmiy qo‘llanmalar

[Laravel Telescope](https://laravel.com/docs/13.x/telescope) · [Nightwatch](https://nightwatch.laravel.com/docs/start-guide) · [Scheduler](https://laravel.com/docs/13.x/scheduling) · [Queue](https://laravel.com/docs/13.x/queues) · [Notifications](https://laravel.com/docs/13.x/notifications) · [Testing](https://laravel.com/docs/13.x/testing)