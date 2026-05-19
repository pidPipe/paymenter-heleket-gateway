# Heleket Gateway for Paymenter

Шлюз для приёма криптовалютных платежей через [Heleket](https://heleket.com) в [Paymenter](https://paymenter.org).

Поддерживаются BTC, ETH, USDT (TRC20/ERC20/BEP20), TON, LTC, BNB, TRX и др. — список валют определяется настройками вашего Heleket-кабинета.

---

## Возможности

- Создание счетов через Heleket Hosted Payment Page (клиент сам выбирает монету и сеть)
- Полная обработка вебхуков (14 статусов Heleket)
- Проверка подписи входящих вебхуков (MD5 по официальному алгоритму Heleket)
- **Защита от двойных вебхуков** — повторная доставка не активирует услугу второй раз
- Underpayment Tolerance — принимать платежи с допустимым недополучением (0–5%)
- Передача комиссии Heleket клиенту (`subtract`, 0–100%)
- Настраиваемое время жизни счёта (5 мин – 12 часов)
- Подробное логирование в `storage/logs/laravel.log`

---

## Установка

### Требования

- Paymenter **1.5+**
- PHP **8.3+**
- Сайт должен быть доступен по HTTPS из интернета (Heleket шлёт вебхуки)

### Шаги

1. **Скачайте архив** `heleket-gateway.zip`.

2. **Распакуйте** в директорию расширений Paymenter:
   ```bash
   cd /path/to/paymenter
   unzip heleket-gateway.zip -d extensions/Gateways/Heleket
   ```
   В результате должна появиться папка `extensions/Gateways/Heleket/` с файлами `Heleket.php`, `routes.php`, `composer.json`.

3. **Обновите автозагрузку** Composer:
   ```bash
   composer dump-autoload
   ```

4. **Очистите кеш** Paymenter:
   ```bash
   php artisan optimize:clear
   ```
   Docker: эти шаги(3,4) не нужны — контейнер выполняет их автоматически при запуске.

5. **Включите шлюз** в админке:
   `Admin → Extensions → Gateways → Heleket → Enable`

---

## Настройка

### 1. Получите ключи в Heleket

В кабинете Heleket: **Настройки → API → Создать ключ**. Понадобятся:

- **Merchant UUID** — идентификатор вашего магазина
- **Payment API Key** — ключ для подписи запросов на создание платежа

### 2. Заполните настройки в админке Paymenter

`Admin → Extensions → Gateways → Heleket → Configure`:

| Поле | Описание |
|---|---|
| **Merchant UUID** | UUID магазина из Heleket |
| **API Key (Payments)** | Payment API Key из Heleket |
| **Invoice Lifetime (seconds)** | Время жизни счёта. 300–43200. По умолчанию `3600` (1 час) |
| **Underpayment Tolerance (%)** | Допустимое недополучение (0–5). `1` = принять 99%+ суммы как полную оплату |
| **Pass Fee to Customer (%)** | % комиссии Heleket, перекладываемой на клиента (0–100). `100` = клиент платит всю комиссию |
| **Allow Top-Up on Underpayment** | Если включено (по умолчанию) — клиент может доплатить недостающую сумму ещё одной транзакцией. Если выключено — счёт закрывается на первом полученном платеже, даже если он меньше требуемой суммы |

### 3. Webhook URL — настройка не требуется

Плагин автоматически передаёт `url_callback` в каждом запросе на создание платежа — Heleket знает куда слать уведомления без какой-либо ручной настройки в кабинете.

URL формируется из домена вашего Paymenter-сайта:

```
https://ваш-домен.com/extensions/heleket/webhook
```

> Роут автоматически освобождён от CSRF-защиты. Никаких дополнительных действий не требуется ни в Paymenter, ни в кабинете Heleket.

---

## Использование

После настройки шлюз доступен клиентам как обычный способ оплаты.

**Сценарий оплаты:**

1. Клиент создаёт заказ в Paymenter и выбирает Heleket
2. Перенаправляется на страницу Heleket, выбирает криптовалюту и сеть
3. Отправляет платёж на сгенерированный адрес
4. Heleket уведомляет наш сервер через вебхук
5. После статуса `paid` (или `paid_over`) Paymenter активирует услугу

---

## Обработка статусов Heleket

| Статус Heleket | Действие плагина |
|---|---|
| `process`, `check`, `confirm_check` | Транзакция в статусе `processing`, услуга не активируется |
| `paid`, `paid_over` | Успех — `succeeded`, услуга активируется |
| `wrong_amount` | `processing` — ждём доплату |
| `wrong_amount_waiting` | `processing` — Heleket ждёт доплату от клиента |
| `confirmations_waiting` | `processing` — ждём подтверждений сети |
| `fail`, `cancel`, `system_fail` | `failed`, счёт остаётся неоплаченным |
| `locked` | `processing` — средства заблокированы AML-проверкой |
| `refund_process`, `refund_fail`, `refund_paid` | Только логирование, на статус Paymenter не влияет |

---

## Защита от двойных вебхуков

Реализована на двух уровнях:

1. **БД-уровень** — Paymenter использует `updateOrCreate` по полю `transaction_id` (UUID платежа от Heleket). Дубликат строки в `invoice_transactions` создан не будет.

2. **Логика плагина** — перед обработкой проверяется, не был ли уже этот `UUID` финализирован в статусе `succeeded` или `failed`. Если да — webhook возвращает `200 OK` с телом `{"status":"already_processed"}` без повторной активации услуги, рассылки писем и других побочных эффектов.

---

## Безопасность

- Все исходящие запросы подписываются: `md5(base64(json) + api_key)`
- Все входящие вебхуки проверяются по тому же алгоритму
- При невалидной подписи вебхук отклоняется с `HTTP 401`
- Логи подписи не содержат `api_key`

---

## Диагностика

Все события пишутся в `storage/logs/laravel.log` с префиксом `Heleket`:

```bash
tail -f storage/logs/laravel.log | grep -i heleket
```

Типичные сообщения:

- `Heleket webhook: invalid signature` — неверный API-ключ или Heleket изменил формат
- `Heleket webhook: order not found` — `order_id` не соответствует ни одному счёту
- `Heleket webhook: duplicate received` — повторная доставка вебхука (норма)
- `Heleket API error` — ошибка от Heleket при создании платежа

---

## Поддержка

- Документация Heleket API: <https://heleket.com/docs>
- Документация Paymenter: <https://paymenter.org/docs>

## Лицензия

MIT
