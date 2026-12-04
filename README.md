# 🎡 Колесо фортуны KRZMI

Промо-приложение: клиент получает одноразовую ссылку с токеном, крутит колесо
мерча завода KRZMI и выигрывает приз. Стек: **React (Vite)** + **PHP 8 + MySQL**.

## Структура

```
sql/schema.sql        – схема БД + начальные призы
backend/              – PHP API (публичный + админский), почта менеджеру
frontend/             – React-приложение «Колесо фортуны» + режим мока без бэкенда
```

## Быстрый запуск БЕЗ бэкенда (тестирование фронтенда)

Нужен только Node.js ≥ 18:

```bash
cd frontend
npm install
npm run mock          # vite в режиме VITE_MOCK=1
# открыть http://localhost:5173/?mock=1
```

Мок полностью повторяет контракт реального API (`segments` / `status` / `spin`):
одноразовые токены, взвешенный по остатку выбор приза (stock=0 → шанс 0%),
списание остатка, «письмо менеджеру» пишется в консоль браузера (F12).
Состояние живёт в localStorage — переживает перезагрузку страницы.

Вверху появляется жёлтый баннер режима теста с быстрыми ссылками:

| ссылка | что проверяет |
|---|---|
| клиент №1–№3 | обычная крутка |
| просрочен | истёкшая ссылка (страница «Ссылка недействительна») |
| уже выигран | повторный визит: результат показан сразу, крутка заблокирована |
| + новый токен | генерация ещё одной тестовой ссылки |
| ↺ сброс | сброс остатков призов и токенов к начальным |

Также мок можно включить на любом собранном стенде параметром URL:
`.../?mock=1#/spin/<токен>` (режим запоминается в localStorage, отключается `?mock=0`).
Статичная сборка мока: `npm run mock:build` → `dist/` (можно отдать любым
веб-сервером без PHP).

## Полный запуск (PHP + MySQL)

### 1. База данных
```bash
mysql -u root -p < sql/schema.sql
```

### 2. Бэкенд
```bash
cd backend
copy config\config.php.example config\config.php       # Windows (cp на Linux/macOS)
copy config\local-config.php.example config\local-config.php
#   config.php        — базовые/продовые настройки (структура, дефолты);
#   local-config.php  — локальные переопределения: БД, SMTP, mail_transport, frontend_url.
#   Если local-config.php нет, работает только config.php. Оба файла в .gitignore.
php scripts/create_admin.php admin <пароль>            # учётка администратора
php -S localhost:8080 -t public public/router.php      # dev-сервер PHP
```
Админка: http://localhost:8080/admin/ (учётки, prizes/остатки, клиенты,
генерация одноразовых ссылок, список выигрышей, настройки).

Почта о выигрышах (`mail_transport`): `log` (письма в backend/logs/mail.log),
`mail` (функция mail()), `smtp` (собственный SMTP-клиент в src/Mailer.php,
настройки в секции `smtp` local-config.php: host/port/username/password/
encryption ssl|starttls) или `phpmailer` (composer require phpmailer/phpmailer).

#### Размещение за пределами встроенного PHP-сервера (Apache/nginx/IIS)
Точка входа — `backend/public/index.php` (роутинг `/admin -> админка`,
`/api/* -> api/*.php`). В репозитории готовы `backend/public/.htaccess` (Apache)
и `backend/public/web.config` (IIS, нужен модуль URL Rewrite).
**Document root должен указывать на `backend/public`** — иначе `/admin` отдаёт 404,
потому что запрос уходит не в этот каталог. Подробности — в разделе «Запуск на IIS».

#### Единый фронт (колесо + админка в одной папке)
Фронтендов теперь два только в исходниках, а на сервере — ОДИН сайт:
`vite build` выкладывает собранное колесо прямо в `backend\public`
(`frontend/vite.config.js`: `build.outDir = '../backend/public'`,
`emptyOutDir = false` — папка `admin\` при сборке не удаляется).

```bash
cd frontend && npm run build     # -> ../backend/public/index.html + assets/
```

Итоговая структура корня сайта (`backend\public`):
```
index.html, assets\   - колесо (SPA), http://localhost:8080/#/spin/<token>
admin\index.html      - админка,     http://localhost:8080/admin/
api\public.php        - публичный API колеса
api\admin.php         - API админки
index.php             - фронт-контроллер (всё, чего нет на диске)
web.config / .htaccess- правила rewrite для IIS / Apache
prizes\*.png          - картинки призов (опционально)
```
Никаких отдельных сайтов/портов/прокси для фронта — страница колеса и
админка обращаются к `/api/...` на том же домене.

#### Запуск на IIS (Windows)
1. Установить PHP (Recommendations: VC redistributable + FastCGI) и включить роль
   IIS с «Common HTTP Features → Static Content», «Application Development → CGI»
   и модулем **URL Rewrite** (iis.net/download/urlrewrite — без него web.config игнорируется).
2. Сайт IIS → Physical path = `<repo>\backend\public` (не корень репозитория!).
   Порт, например, 8080. Это ЕДИНСТВЕННЫЙ сайт: колесо, админка и API — отсюда.
3. Перед публикацией выполнить `npm run build` в `frontend` (сборка попадёт
   в `backend\public` автоматически) и скопировать всю папку на сервер.
4. Пул приложений: Managed pipeline = Integrated; проверить, что `.php`
   обрабатывается FastCGI-модулем (PHP Handler на сайте).
5. Права: чтение для `IUSR`/`IIS_IUSRS` на `backend\public`; запись на
   `backend\logs` (для mail_transport=log).
6. БД: установить MySQL, импортировать `sql\schema.sql`, создать
   `config\config.php` и `config\local-config.php`, затем
   `php scripts\create_admin.php admin <пароль>` (из каталога backend).
7. Проверка: `http://localhost:8080/` → колесо;
   `http://localhost:8080/api/public.php?action=segments` → JSON сегментов;
   `http://localhost:8080/admin/` → форма входа.
   Если `/admin` всё ещё 404 — URL Rewrite не установлен либо physical path
   указан неверно; временный обход без rewrite: использовать прямые URL
   `/admin/index.html`, `/api/public.php?...`, `/api/admin.php?...`.

### 3. Фронтенд (реальный API)
```bash
cd frontend
npm install
npm run dev           # http://localhost:5173, прокси /api -> :8080
```

Тестовая ссылка: `http://localhost:5173/#/spin/<token>` — токен берётся из
админки (раздел «Ссылки»), либо в режиме мока из баннера.

## Как это работает

1. Админ создаёт клиента и генерирует одноразовый токен (срок действия — настройка).
2. Клиент открывает ссылку, нажимает «Испытай удачу».
3. Сервер в транзакции выбирает приз взвешенно (`stock * weight`), уменьшает
   остаток, помечает токен использованным, пишет выигрыш и шлёт письмо менеджеру.
4. Колесо анимируется и останавливается ровно на выигранном сегменте;
   поверх — увеличенная картинка приза и сверкающая надпись «Вы выиграли …!».
