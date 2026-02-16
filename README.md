# Проект на Symfony с демонстрацией Redis

Краткое описание проекта, как запускать приложение и **подробное** описание интеграции Redis и основных понятий Symfony.

---

## Содержание

1. [Требования и запуск](#1-требования-и-запуск)
2. [Структура проекта](#2-структура-проекта)
3. [Основы Symfony в этом проекте](#3-основы-symfony-в-этом-проекте)
4. [Redis: общая схема](#4-redis-общая-схема)
5. [Конфигурация Redis](#5-конфигурация-redis)
6. [Сервис подключения к Redis](#6-сервис-подключения-к-redis)
7. [Контроллер и демо-страницы](#7-контроллер-и-демо-страницы)
8. [Описание каждой демо-страницы](#8-описание-каждой-демо-страницы)
9. [Ключевые файлы](#9-ключевые-файлы)

---

## 1. Требования и запуск

- **Docker** и **Docker Compose**
- Клонировать репозиторий, в корне выполнить:

```bash
docker compose up -d
```

Сервисы:

- **nginx** — веб-сервер, порт 80
- **php** — приложение Symfony (PHP 8.4 + ext-redis, ext-amqp и др.)
- **db** — MySQL 8.4, порт 3306
- **redis** — Redis 7, порт 6379
- **rabbitmq** — RabbitMQ, порты 5672 (AMQP) и 15672 (Management UI)

Приложение доступно по адресу **http://localhost** (или ваш хост в `docker-compose`).

Раздел с демо Redis: **http://localhost/redis**.

---

## 2. Структура проекта

```
├── config/                 # Конфигурация Symfony
│   ├── packages/           # Настройки бандлов (cache, doctrine, framework и т.д.)
│   │   └── cache.yaml      # Включение Redis для кэша приложения
│   ├── services.yaml       # Регистрация сервисов (в т.ч. Redis)
│   └── routes.yaml         # Подключение маршрутов из контроллеров
├── docker/                 # Docker (PHP, nginx)
├── docker-compose.yml
├── src/
│   ├── Controller/         # HTTP: обработка запросов и ответов
│   │   ├── PostController.php
│   │   └── RedisController.php
│   ├── Entity/             # Сущности Doctrine (модели БД)
│   ├── Form/               # Формы Symfony
│   ├── Repository/         # Запросы к БД
│   └── Service/            # Бизнес-логика и утилиты
│       └── RedisConnectionFactory.php
├── templates/              # Шаблоны Twig
│   ├── base.html.twig
│   ├── post/
│   └── redis/              # Страницы раздела Redis
└── .env                    # Переменные окружения (REDIS_DSN, DATABASE_URL и т.д.)
```

---

## 3. Основы Symfony в этом проекте

### 3.1. Контроллеры и маршруты

- **Контроллер** — класс в `src/Controller/`, методы которого обрабатывают HTTP-запросы.
- **Маршрут (route)** — связка URL + HTTP-метод → метод контроллера. В этом проекте маршруты задаются **атрибутами** над классом и методами:

```php
#[Route('/redis')]           // префикс для всех методов класса
final class RedisController
{
    #[Route(name: 'app_redis_index', methods: ['GET'])]
    public function index(\Redis $redis): Response
```

- URL `/redis` (GET) вызывает `RedisController::index()`.
- Имя маршрута `app_redis_index` используется в шаблонах: `path('app_redis_index')` даёт URL `/redis`.

Файл `config/routes.yaml` подключает все контроллеры из `src/Controller/`, поэтому отдельно прописывать каждый маршрут не нужно.

### 3.2. Контейнер сервисов и autowiring

- В Symfony почти все объекты приложения — **сервисы**: они создаются один раз (или по правилам контейнера) и подставляются туда, где нужны.
- **Autowiring** — контейнер смотрит на тип аргумента (например `\Redis`, `Request`, `PostRepository`) и подставляет нужный сервис. Явно описывать каждый аргумент не обязательно.
- Пример: в `RedisController::index(\Redis $redis)` контейнер подставляет сервис с id `Redis`, который создаётся через фабрику (см. ниже).

### 3.3. Конфигурация и переменные окружения

- Основная конфигурация — YAML в `config/`. Для кэша используется `config/packages/cache.yaml`.
- Секреты и адреса сервисов хранятся в **переменных окружения**. В разработке они задаются в `.env`. В коде и конфигах к ним обращаются так: `%env(REDIS_DSN)%` — подставится значение `REDIS_DSN` из окружения.

### 3.4. Шаблоны Twig

- Шаблоны лежат в `templates/`. Расширение `.html.twig`.
- Наследование: например `{% extends 'base.html.twig' %}`, переопределение блоков `{% block title %}`, `{% block body %}`.
- Переменные передаются из контроллера: `$this->render('redis/index.html.twig', ['ping' => $ping])` — в шаблоне доступны `{{ ping }}`, `{{ info }}` и т.д.
- `path('имя_маршрута', { 'id': 1 })` — генерация URL по имени маршрута.

### 3.5. Безопасность форм (CSRF)

- Для форм включена защита от подделки запросов (CSRF). В шаблоне в форму добавляется скрытое поле с токеном: `csrf_token('redis_key_value')`. В контроллере проверка: `$this->isCsrfTokenValid('redis_key_value', $request->request->getString('_csrf_token', ''))`.

---

## 4. Redis: общая схема

В проекте Redis используется в двух вариантах:

1. **Кэш приложения (Symfony Cache)**  
   Через конфиг `framework.cache`: пул `cache.app` хранит данные в Redis. Используется стандартный API кэша (get/set по ключу, TTL). Подходит для кэширования результатов запросов, страниц, данных из БД.

2. **Прямое подключение к Redis (`\Redis`)**  
   Отдельный сервис `Redis`, созданный фабрикой. Нужен для «сырых» команд Redis: счётчики (INCR/DECR), списки (LPUSH, LRANGE), хеши (HSET, HGETALL) и т.д. — то, что выходит за рамки простого key-value кэша.

Оба варианта подключаются к одному и тому же Redis по `REDIS_DSN` из `.env`.

---

## 5. Конфигурация Redis

### 5.1. Переменная окружения

В `.env`:

```env
REDIS_DSN=redis://redis:6379
```

- `redis` — имя сервиса в `docker-compose` (хост внутри сети контейнеров).
- Порт 6379 — стандартный порт Redis.

### 5.2. Кэш приложения в Redis

Файл: **`config/packages/cache.yaml`**

```yaml
framework:
  cache:
    app: cache.adapter.redis
    default_redis_provider: '%env(REDIS_DSN)%'
```

- **`app`** — имя пула кэша по умолчанию для приложения. Значение `cache.adapter.redis` означает, что этот пул хранит данные в Redis.
- **`default_redis_provider`** — DSN подключения к Redis. `%env(REDIS_DSN)%` подставляет переменную из `.env`.

В коде можно инжектить пул кэша по имени сервиса `cache.app` и использовать его для записи/чтения с TTL (как в демо «Cache-aside»).

---

## 6. Сервис подключения к Redis

### 6.1. Зачем отдельный сервис и фабрика

- Класс `\Redis` из расширения PHP (ext-redis) не создаётся сам по себе: нужно вызвать `new \Redis()` и затем `connect(...)` с хостом и портом из DSN.
- В Symfony объекты обычно создаёт контейнер. Чтобы он мог создавать `\Redis`, используется **фабрика (factory)** — метод, который возвращает готовый объект.

### 6.2. Фабрика

Файл: **`src/Service/RedisConnectionFactory.php`**

- Статический метод `create(string $dsn): \Redis`:
  - разбирает DSN через `parse_url()`;
  - создаёт `new \Redis()`, вызывает `connect($host, $port)`;
  - при наличии пароля — `auth()`;
  - при наличии номера БД в path (например `redis://host/1`) — `select($db)`.

Вся логика подключения сосредоточена в одном месте; при смене DSN менять нужно только конфигурацию.

### 6.3. Регистрация в контейнере

Файл: **`config/services.yaml`**

```yaml
parameters:
  redis_dsn: '%env(REDIS_DSN)%'

services:
  Redis:
    class: Redis
    factory: ['App\Service\RedisConnectionFactory', 'create']
    arguments: ['%redis_dsn%']
```

- **`Redis`** — id сервиса. При запросе типа `\Redis` в конструкторе или в методе контроллера контейнер подставит этот экземпляр (один на всё приложение — singleton по умолчанию).
- **`factory`** — создание объекта через `RedisConnectionFactory::create(...)`.
- **`arguments`** — в фабрику передаётся DSN из параметра `redis_dsn`, который берётся из окружения.

В итоге в любом контроллере или сервисе можно указать `\Redis $redis` в аргументах — получите одно и то же подключение к Redis.

---

## 7. Контроллер и демо-страницы

Файл: **`src/Controller/RedisController.php`**

- Класс помечен атрибутом `#[Route('/redis')]` — все маршруты в нём имеют префикс `/redis`.
- Зависимости (`\Redis`, `Request`, `PostRepository`, `CacheItemPoolInterface`) подставляются автоматически. Для пула кэша явно указано, что нужен именно `cache.app`: атрибут `#[Autowire(service: 'cache.app')]` на параметре `CacheItemPoolInterface $cachePool`.

| Маршрут (имя)           | URL                    | Метод   | Назначение                          |
|-------------------------|------------------------|--------|-------------------------------------|
| `app_redis_index`       | `/redis`               | GET    | Обзор: PING, INFO, ссылки на демо   |
| `app_redis_key_value`   | `/redis/key-value`     | GET/POST | Ключ–значение и TTL               |
| `app_redis_counter`     | `/redis/counter`       | GET/POST | Счётчик INCR/DECR                 |
| `app_redis_list`        | `/redis/list`          | GET/POST | Список (LPUSH, LRANGE)            |
| `app_redis_hash`        | `/redis/hash`          | GET/POST | Хеш (HSET, HGETALL)               |
| `app_redis_cache_demo`  | `/redis/cache-demo/{id}` | GET  | Cache-aside для поста по id        |

Все формы защищены CSRF (скрытое поле `_csrf_token` и проверка в контроллере).

---

## 8. Описание каждой демо-страницы

### 8.1. Главная страница `/redis`

- **Цель:** проверить подключение к Redis и показать базовую информацию о сервере.
- **Команды Redis:**
  - `PING` — проверка соединения (ожидается ответ, например `+PONG` или true в зависимости от клиента).
  - `INFO` — возвращает блоки (server, memory, clients, keyspace и т.д.): версия Redis, использование памяти, число ключей в БД и т.п.
- В шаблоне выводятся: результат PING, версия, число подключённых клиентов, память, количество ключей в db0.

### 8.2. Ключ–значение и TTL `/redis/key-value`

- **Цель:** показать базовый тип данных Redis — строка по ключу и время жизни (TTL).
- **Команды Redis:**
  - **SET** — записать строку по ключу: `$redis->set($key, $value)`.
  - **SETEX** — записать строку с TTL в секундах: `$redis->setex($key, $ttlSeconds, $value)`.
  - **GET** — прочитать значение по ключу: `$redis->get($getKey)`.
  - **TTL** — оставшееся время жизни ключа в секундах: `$redis->ttl($key)`. Возвращает -1, если ключ без TTL, -2 если ключа нет.
- На странице: форма «записать ключ» (ключ, значение, TTL) и форма «прочитать ключ». После чтения показываются значение и TTL.

### 8.3. Счётчик `/redis/counter`

- **Цель:** атомарный счётчик — типичный сценарий для Redis (счётчики просмотров, лайков, ограничение по rate и т.д.).
- **Команды Redis:**
  - **INCR** — увеличить значение на 1: `$redis->incr(self::KEY_COUNTER)`.
  - **DECR** — уменьшить на 1: `$redis->decr(self::KEY_COUNTER)`.
  - **GET** — прочитать текущее значение: `$redis->get(self::KEY_COUNTER)`.
  - **SET** — сброс в 0: `$redis->set(self::KEY_COUNTER, 0)`.
- Ключ в демо: `redis_demo:counter`. Кнопки «+1», «−1», «Сбросить в 0»; отображается текущее значение.

### 8.4. Список `/redis/list`

- **Цель:** тип данных Redis «list» — упорядоченная последовательность строк (очередь, лента последних событий).
- **Команды Redis:**
  - **LPUSH** — добавить элемент в начало списка: `$redis->lPush(self::KEY_LIST, $item)`.
  - **LTRIM** — обрезать список, оставив только диапазон индексов: `$redis->lTrim(self::KEY_LIST, 0, self::LIST_MAX - 1)` (храним только последние N элементов).
  - **LRANGE** — получить диапазон элементов: `$redis->lRange(self::KEY_LIST, 0, -1)` (0..-1 — все элементы).
- Ключ в демо: `redis_demo:list`. Форма «добавить элемент»; ниже выводится текущее содержимое списка.

### 8.5. Хеш `/redis/hash`

- **Цель:** тип данных Redis «hash» — один ключ с несколькими полями (field → value), аналог объекта или строки в БД.
- **Команды Redis:**
  - **HSET** — установить поле: `$redis->hSet(self::KEY_HASH, $field, $value)`.
  - **HGETALL** — получить все поля ключа: `$redis->hGetAll(self::KEY_HASH)` (массив field => value).
- Ключ в демо: `redis_demo:user`. Форма «поле + значение»; таблица со всеми полями и значениями.

### 8.6. Cache-aside `/redis/cache-demo/{id}`

- **Цель:** показать паттерн «cache-aside» с использованием Symfony Cache (пул `cache.app`, хранилище — Redis).
- **Логика:**
  1. По переданному `id` запрашивается элемент из пула кэша по ключу вида `post_{id}`.
  2. Если кэш пуст (`!$cacheItem->isHit()`):
     - пост загружается из БД через `PostRepository`;
     - данные сохраняются в кэш на 60 секунд (`expiresAfter(60)`);
     - в шаблон передаётся флаг «источник: БД».
  3. Если кэш есть — данные берутся из кэша, флаг «источник: Redis (кэш)».
- **API кэша (PSR-6):**
  - `$cachePool->getItem($cacheKey)` — получить элемент по ключу;
  - `$cacheItem->isHit()` — есть ли значение в кэше;
  - `$cacheItem->set($data)`, `$cacheItem->expiresAfter(60)`, `$cachePool->save($cacheItem)` — запись в кэш с TTL.
- В шаблоне отображаются пост (id, title, body) и источник данных (кэш или БД). Повторное открытие той же страницы в течение 60 секунд отдаёт данные из Redis.

---

## 9. Ключевые файлы

| Файл | Назначение |
|------|------------|
| `.env` | `REDIS_DSN` и другие переменные окружения |
| `config/packages/cache.yaml` | Включение Redis для пула кэша приложения |
| `config/services.yaml` | Параметр `redis_dsn`, сервис `Redis` через фабрику |
| `src/Service/RedisConnectionFactory.php` | Создание подключения к Redis по DSN |
| `src/Controller/RedisController.php` | Маршруты и логика всех демо Redis |
| `templates/redis/*.html.twig` | Шаблоны страниц раздела Redis |
| `templates/base.html.twig` | Базовый шаблон и навигация (ссылка на /redis) |
| `docker-compose.yml` | Сервис `redis` и сеть для доступа из PHP-контейнера |

---

После запуска контейнеров откройте **http://localhost/redis** и пройдите по разделам — так можно по шагам посмотреть, как в Symfony настроен Redis и как используются основные команды и кэш.
