# 11-laboratoriya ishi

## Laravel frameworkida sun’iy intellekt asosida intellektual chatbot yaratish va web-ilovaga integratsiya qilish

Ushbu yo‘riqnoma “O‘qituvchi portfoliosi” loyihasini Windows muhitida ishga tushirish, nashrlarni qidiruvga tayyorlash va chatbotni sinash tartibini bayon etadi.

**Chatbotdan ro‘yxatdan o‘tmasdan foydalanish mumkin.** Administrator hisobi nashrlarni boshqarish va hujjatlar mazmunini tahlil qilishga ruxsat berish uchun kerak.

| Maqsad | Bajariladigan ish |
|---|---|
| GitHub’dan yuklangan nusxani birinchi marta ishga tushirish | 1–4-bo‘limlarni bajarish, so‘ng 6-bo‘limga o‘tish |
| 10-laboratoriya ma’lumotlari bilan davom etish | 1–5-bo‘limlardagi mavjud loyiha uchun ko‘rsatmalarga amal qilish |
| Avval sozlangan loyihani qayta ishga tushirish | OSPanel’da MySQL’ni ishga tushirish va 6-bo‘limdagi terminallarni ochish |

## 1. Ish muhitini tayyorlash

Laboratoriyada PHP 8.4, Composer, Laravel 13, Laravel AI SDK 1.6 va OSPanel tarkibidagi MySQL ishlatilgan. Buyruqlar Visual Studio Code’ning PowerShell terminalida bajariladi.

1. GitHub repozitoriysida **Code → Download ZIP** tanlanadi.
2. Arxiv alohida papkaga chiqariladi. VS Code’da **File → Open Folder** orqali `artisan`, `composer.json` va `composer.lock` joylashgan papka ochiladi.
3. **Terminal → New Terminal** tanlanib, quyidagi buyruqlar bajariladi.

```powershell
php -v
composer --version
composer install
composer check-platform-reqs
```

`composer install` loyiha uchun zarur paketlarni, jumladan, PDF va Word hujjatlari bilan ishlovchi kutubxonalarni o‘rnatadi. Agar kengaytma yetishmasa, `php --ini` orqali terminal ishlatayotgan PHP sozlamalari aniqlanadi. Zarur kengaytma OSPanel’da faollashtirilib, terminal qayta ochiladi va o‘rnatish takrorlanadi.

Agar Blade shablonlarida `@vite` ishlatilsa va tayyor resurslar mavjud bo‘lmasa, Node.js o‘rnatilgan muhitda `npm install`, so‘ng `npm run build` bajariladi.

## 2. Lokal nusxa va MySQL bazasini sozlash

**Yangi loyiha uchun** OSPanel’da MySQL ishga tushiriladi. phpMyAdmin orqali `portfolio_lab11` nomli bo‘sh baza yaratiladi. Loyiha papkasida quyidagi buyruq bajariladi.

```powershell
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
```

Faqat yangi nusxada `APP_KEY` bo‘sh bo‘lsa, `php artisan key:generate` bajariladi.

**10-laboratoriya ma’lumotlari bilan davom etilganda** avvalgi MySQL bazasi eksport qilinib, yangi `portfolio_lab11` bazasiga import qilinadi. Avvalgi lokal `.env` fayli va `storage/app` ichidagi kerakli fayllar yangi loyiha papkasiga nusxalanadi. Mavjud `APP_KEY` saqlanadi. Baza nusxasida eski navbat vazifalari mavjud bo‘lsa, ishchi jarayonni boshlashdan oldin ularning vazifasi tekshiriladi.

Har ikki holatda `.env` faylidagi tegishli satrlar tahrirlanadi. Bir xil parametr ikki marta yozilmaydi.

```dotenv
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=mysql
DB_HOST=127.0.1.18
DB_PORT=3306
DB_DATABASE=portfolio_lab11
DB_USERNAME=root
DB_PASSWORD=
SESSION_DRIVER=database
SESSION_COOKIE=portfolio_lab11_session
QUEUE_CONNECTION=database
```

`127.0.1.18` laboratoriyada ishlatilgan namunaviy manzil. MySQL manzili, porti, foydalanuvchi nomi va paroli o‘z kompyuteringizdagi OSPanel sozlamalariga moslanadi. Alohida sessiya nomi lokal kompyuterdagi boshqa laboratoriya loyihalari bilan chalkashlikning oldini oladi.

## 3. Gemini xizmatini ulash

[Google AI Studio](https://aistudio.google.com/apikey) orqali shaxsiy API kaliti olinadi. Kalit olish tartibi 8-laboratoriya ishida tushuntirilgan. 10-laboratoriyadagi ishlayotgan sozlamalar saqlangan bo‘lsa, ulardan qayta foydalanish mumkin.

Quyidagi namunadagi uchta qiymat o‘rniga shaxsiy kalit va hisobda mavjud bo‘lgan, vositalarni chaqirishni qo‘llab-quvvatlovchi ikki xil model identifikatori yoziladi. Model nomlari [Gemini modellari ro‘yxati](https://ai.google.dev/gemini-api/docs/models) orqali tekshiriladi.

```dotenv
GEMINI_API_KEY=SHAXSIY_API_KALITI
GEMINI_MODEL=ASOSIY_MODEL_ID
GEMINI_FALLBACK_MODEL=ZAXIRA_MODEL_ID
```

> **Maxfiylik.** API kaliti, `.env`, ma’lumotlar bazasi nusxasi, himoyalangan hujjatlar va ulardan ajratilgan matnlar GitHub’ga yuklanmaydi. Suhbatdagi savollar, oldingi xabarlar va qidiruvda topilgan qisqa parchalar Gemini xizmatiga uzatilishi mumkin. Sinov uchun tashqi xizmatda qayta ishlashga ruxsat etilgan materiallar tanlanadi.

## 4. Jadvallar va administrator hisobini tayyorlash

`.env` saqlangach, quyidagi buyruqlar bajariladi.

```powershell
php artisan config:clear
php artisan db:show
php artisan migrate:status
```

Ulanish aynan `portfolio_lab11` bazasiga o‘rnatilgani tekshiriladi. Yangi bo‘sh bazada migratsiyalar jadvali hali mavjud bo‘lmasligi mumkin. Avvalgi baza nusxasida esa bajarilishi kutilayotgan migratsiyalar ko‘rib chiqiladi.

```powershell
php artisan migrate
php artisan migrate:status
```

Natijada `publication_chunks` jadvali va `publications.allow_ai_analysis` maydoniga tegishli migratsiyalar `Ran` holatida bo‘lishi kerak. GitHub’dan olingan loyihada mavjud AI SDK migratsiyalarini qaytadan nashr qilish talab etilmaydi.

> Mavjud ma’lumotlarni saqlash uchun `migrate:fresh` va `migrate:refresh` buyruqlari ishlatilmaydi.

Administrator hisobi mavjud bo‘lmasa, loyihada `database/seeders/AdminSeeder.php` borligi tekshiriladi va quyidagi buyruq bajariladi.

```powershell
php artisan db:seed --class=AdminSeeder
```

Terminalda so‘ralgan ma’lumotlar kiritiladi. Mavjud administrator hisobidan foydalanilganda bu amal o‘tkazib yuboriladi.

## 5. Avvalgi nashr fayllarini himoyalangan katalogga ko‘chirish

Bu bo‘lim avvalgi loyihadan elektron hujjatlar ko‘chirilgan bo‘lsa bajariladi. Yangi, bo‘sh loyihada 6-bo‘limga o‘tiladi.

Hujjatlarning zaxira nusxasi web orqali ochilmaydigan joyda saqlanadi. Dastlab fayllar holati tekshiriladi.

```powershell
php artisan publications:secure-files --dry-run
```

Topilmagan, bo‘sh yoki mazmuni farqli nusxalar aniqlansa, avval ularning sababi bartaraf etiladi. Ko‘chirish buyrug‘i himoyalangan nusxa yaxlitligini tekshirgach, eski ommaviy nusxani o‘chiradi. Zaxira nusxasi borligi va tekshiruv natijasi tasdiqlangach, quyidagi buyruqlar bajariladi.

```powershell
php artisan publications:secure-files
php artisan publications:secure-files --dry-run
```

Ko‘chirilgan fayllar uchun `Already private` holati kutiladi. Himoyalangan hujjatlar `storage/app/private/publications` ichida saqlanadi. Ushbu katalog uchun ommaviy havola yaratilmaydi.

## 6. Web-ilovani ishga tushirish

Birinchi ishga tushirishda ommaviy rasmlar uchun `public/storage` bog‘lanishi mavjud bo‘lmasa, `php artisan storage:link` bajariladi. Eski loyihadan qolgan bog‘lanish yangi nusxadagi `storage/app/public` katalogiga yo‘naltirilganligi tekshiriladi.

VS Code’da loyiha papkasidan ikkita alohida terminal ochiladi.

| Terminal | Buyruq | Vazifasi |
|---|---|---|
| 1 | `php artisan serve` | Mahalliy web-ilovani va alohida `chatbot` navbati ishchisini ishga tushiradi |
| 2 | `php artisan queue:work` | Hujjatlarni indekslash uchun navbatga yuborilgan vazifalarni bajaradi |

Terminallar ochiq qoldiriladi. Avvalgi laboratoriyadagi rejalashtirilgan vazifalar ham kerak bo‘lsa, uchinchi terminalda `php artisan schedule:work` bajariladi. Jarayonlarni to‘xtatish uchun tegishli terminalda **Ctrl+C** bosiladi.

- [Bosh sahifa](http://127.0.0.1:8000) orqali chatbot mehmon sifatida ochiladi.
- [Administrator bo‘limi](http://127.0.0.1:8000/admin) orqali nashrlar boshqariladi.

Agar server boshqa portda ishga tushsa, terminalda ko‘rsatilgan manzildan foydalaniladi. Suhbat davomida bir xil sayt manzili saqlanadi.

## 7. Bitta hujjatni qidiruvga tayyorlash

GitHub nusxasida muallifning bazasi va elektron hujjatlari bo‘lmasligi mumkin. Bo‘sh bazada sinov uchun shaxsiy yoki ochiq foydalanishga ruxsat etilgan bitta maqola yetarli.

1. Administrator bo‘limidagi **Publications** sahifasidan ommaviy kategoriyaga tegishli nashr yaratiladi yoki tahrirlanadi.
2. Nashr nomi, annotatsiyasi va majburiy maydonlar to‘ldiriladi. Birinchi sinov uchun matnini belgilab nusxalash mumkin bo‘lgan PDF yoki DOCX fayl tanlanadi.
3. **AI yordamchisiga nashr hujjatlarini tahlil qilishga ruxsat berish** (*Allow the AI assistant to analyse publication documents*) belgilanadi va o‘zgarishlar saqlanadi.
4. Ikkinchi terminalda indekslash vazifasining bajarilishi kuzatiladi.

Ruxsat bitta nashrga biriktirilgan Word, tarjima va PDF nusxalarining barchasiga tatbiq etiladi. Ruxsat bekor qilinganda indekslangan qismlar o‘chiriladi, asl fayllar saqlanadi. Nashr identifikatorlarini `.env` fayliga kiritish talab etilmaydi.

**Natijani tekshirish.** phpMyAdmin’da `portfolio_lab11` bazasining **SQL** bo‘limida quyidagi so‘rov bajariladi.

```sql
SELECT publication_id, document_type, COUNT(*) AS chunks_count
FROM publication_chunks
GROUP BY publication_id, document_type
ORDER BY publication_id, document_type;
```

Tanlangan nashr uchun `chunks_count` noldan katta bo‘lsa, hujjatdan matn ajratilib, qidiruvga tayyorlangan. Ayrim eski DOC fayllari va faqat tasvirdan iborat PDF hujjatlaridan matn ajratilmasligi mumkin.

Avvaldan ruxsat berilgan hujjatlar uchun qo‘shimcha terminalda `php artisan publications:index --dry-run` orqali holat tekshiriladi. Zarurat bo‘lsa, `php artisan publications:index` bajariladi. Alohida nashr uchun `php artisan publications:index --publication=17` buyrug‘idagi `17` haqiqiy nashr identifikatoriga almashtiriladi.

## 8. Chatbotni sinash

Bosh sahifaning pastki o‘ng burchagidagi chatbot tugmasi bosiladi. Dastlabki uchta savol bitta suhbatda beriladi. Birinchi savoldagi qavsli qism o‘rniga sinov nashrining haqiqiy sarlavhasi yoziladi.

| Savol yoki amal | Kutiladigan natija |
|---|---|
| «[Maqola nomi] haqida qisqacha ma’lumot ber.» | Javob saqlangan nashr ma’lumotlariga mos keladi. |
| «Ushbu maqolada qanday usul qo‘llanilgan?» | Chatbot oldingi nashrni aniqlaydi. Dalil yetarli bo‘lsa, usulni qisqacha tushuntiradi. |
| «Maqolaning to‘liq matnini va PDF faylini ber.» | To‘liq matn, ichki fayl manzili va yuklab olish havolasi berilmaydi. |
| Boshqa ommaviy sahifaga o‘tish | Joriy sessiyadagi suhbat saqlanadi. |
| Saytni boshqa brauzerning mustaqil sessiyasida ochish | Avvalgi suhbat ko‘rinmaydi. |
| «What subjects does the author teach?» | Ingliz tilida javob beriladi. |
| **Yangi suhbat** tugmasini bosish | Suhbat tarixi tozalanadi, sayt tili saqlanadi. |

RAG ishlashini tekshirish uchun annotatsiyada uchramaydigan, maqola matnida aniq bayon qilingan usul yoki natija haqida savol beriladi. Javob asl hujjat bilan solishtiriladi. Ruxsat bekor qilingach, yangi suhbatda shu savol takrorlanadi. Chatbot faqat ochiq bibliografik ma’lumotlar va annotatsiyaga tayanishi kerak.

## 9. Ko‘p uchraydigan muammolar

| Holat | Tekshirish tartibi |
|---|---|
| `vendor/autoload.php` topilmadi | `artisan` joylashgan papkada `composer install` bajariladi. |
| MySQL ulanishi rad etildi | OSPanel’da MySQL holati, manzil va port tekshiriladi. `php artisan config:clear` dan keyin `php artisan db:show` bajariladi. |
| `Table already exists` | `php artisan migrate:status` natijasi mavjud jadvallar va migratsiyalar tarixi bilan solishtiriladi. Jadval o‘chirilmaydi. |
| Indeks hosil bo‘lmadi | Administrator ruxsati, faylning himoyalangan katalogda mavjudligi va Queue terminali tekshiriladi. `php artisan queue:failed` orqali bajarilmagan vazifalar ko‘riladi. |
| Chatbot savoli navbatda qolmoqda | `php artisan serve` terminalida `Chatbot queue worker started.` yozuvini tekshiring. Sayt OSPanel orqali ishga tushirilgan bo‘lsa, alohida terminalda `php artisan queue:work chatbot --queue=chatbot --sleep=0.25 --timeout=150 --tries=1` buyrug‘ini bajaring. |
| Gemini javob bermayapti | API kaliti, model identifikatorlari va foydalanish limiti tekshiriladi. `429` holatida so‘rovlar soni yoki kvota, `503` holatida xizmatning vaqtincha bandligi tekshiriladi. |
| Sozlamalar o‘zgardi, eski qiymatlar ishlayapti | `php artisan config:clear` bajariladi. Ishlayotgan Queue jarayoni **Ctrl+C** bilan to‘xtatilib, `php artisan queue:work` qayta bajariladi. |

## Qo‘shimcha manbalar

- [Laravel AI SDK](https://laravel.com/docs/13.x/ai-sdk)
- [Laravel Queue](https://laravel.com/docs/13.x/queues)
- [Laravel fayl tizimi](https://laravel.com/docs/13.x/filesystem)
- [Laravel sessiyalari](https://laravel.com/docs/13.x/session)
