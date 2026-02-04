# Polylang WooCommerce Lite

Політично простий, але практичний плагін, який додає поведінку Polylang для WooCommerce Products так само, як для Pages/Posts: фільтри в адмінці, коректний імпорт мов, ручне лінкування та автоматичне лінкування по SKU.

## Мета
Зробити Products мовними за правилами Polylang і прибрати типові проблеми:
- у списку продуктів фільтр мов працює неправильно
- імпорт не враховує мову або ламає SKU
- переклади складно лінкувати вручну

## Основний функціонал
- Робочий мовний фільтр у списку продуктів (All / EN / UK / DE тощо).
- CSV імпорт з колонкою `language` і чітким fallback:
  - `language` в CSV → використовується
  - інакше — поточна мова адмінки Polylang
  - інакше — default мова Polylang
- Автолінкування перекладів по SKU після імпорту.
- Експорт CSV із колонкою `language`.
- Метабокс для зміни мови продукту та ручного лінкування перекладів.
- Колонка “Languages” у списку продуктів.
- Автоматична синхронізація вибраних полів між перекладами після оновлення продукту.

## Які кейси вже враховано
- Однаковий SKU у різних мовах.
- Імпорт без `language` колонки.
- Імпорт з `language`, включно з нормалізацією `de_DE`, `en_US`, `ua → uk`.
- Імпорт з `Update existing`: оновлює тільки продукт тієї ж мови.
- Імпорт без `Update existing`: не перезаписує продукт іншої мови.
- Продукти завжди мають рівно одну мову.
- Варіації (`product_variation`) ігноруються.
- При видаленні продукту — переклад відв’язується від інших.

## Автолінкування після імпорту
- Після кожного імпорту виконується linking pass по SKU.
- Якщо для одного SKU є по одному продукту на мову, вони лінкуються.
- Якщо в мові є дублікати — лінкування пропускається, показується попередження.
- Якщо бракує хоча б однієї мови — лінкування пропускається.
- Після імпорту з’являється admin notice зі статистикою лінкування.

## Синхронізація між перекладами
Після оновлення продукту синхронізуються лише визначені поля:
- SKU: `_sku`
- Ціни: `_regular_price`, `_sale_price`, `_price`
- Управління складом: `_manage_stock`, `_stock`, `_stock_status`, `_backorders`, `_low_stock_amount`
- Доставка/логістика: `_weight`, `_length`, `_width`, `_height`
- Shipping class: `product_shipping_class`
- Tax status/class: `_tax_status`, `_tax_class`
- Catalog visibility — увімкнено за замовчуванням
- Featured/Status — опційно

Увімкнути опційні поля:
```php
add_filter('pwl_sync_catalog_visibility', '__return_true');
add_filter('pwl_sync_featured', '__return_true');
add_filter('pwl_sync_status', '__return_true');
```

## Обмеження
- Плагін не робить автоматичний переклад контенту.
- Лінкування по SKU працює лише при наявності чітко визначених мов.

## Вимоги
- WordPress 6.0+
- WooCommerce 8+
- Polylang
- PHP 8.1+

## Розробка (Docker)
1. З кореня репозиторію:
```sh
docker compose -f dev/docker-compose.yml up
```
2. Відкрити `http://localhost:8080` і завершити установку WordPress.
3. Встановити та активувати WooCommerce і Polylang.
4. Активувати **Polylang WooCommerce Lite**.

## Логи
- WP debug log: `dev/logs/pwl-debug.log`

## Імпорт
WooCommerce Products → Import, мапінг колонки `language` (необов’язково).

Рекомендований флоу:
1. Імпорт CSV EN (language=en, Update existing=NO).
2. Імпорт CSV UK/DE (language=uk/de, Update existing=NO).
3. Плагін автоматично лінкує переклади по SKU.

## Експорт
WooCommerce Product Export додає колонку `language` зі slug мови Polylang.

## Налаштування мов для лінкування
За замовчуванням — всі активні мови Polylang. Якщо потрібно обмежити:
```php
add_filter('pwl_link_languages', function () {
    return ['en', 'uk'];
});
```

## Ліцензія
GPL-2.0-or-later
