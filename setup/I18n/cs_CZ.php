<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

return [
    'Update on your return {{ return_ref }}' => 'Aktualizace k vašemu vrácení {{ return_ref }}',
    'A {{ config("store_name") }} account has been created for you' => 'Pro Vás byl vytvořen účet v obchodě {{ config("store_name") }}',
    'Address' => 'Adresa',
    'Category' => 'Kategorie',
    'Confirm your %store account' => 'Potvrďte svůj účet v obchodě {{ config("store_name") }}',
    'Content' => 'Obsah',
    'New order {{ order_ref }} placed on {{ config("store_name") }}' => 'Nová objednávka {{ order_ref }} v obchodě {{ config("store_name") }}',
    'New password request on %store' => 'Žádost o nové heslo v obchodě {{ config("store_name") }}',
    'New York' => 'New York',
    'Order status transition override' => 'Vynucení přechodu stavu objednávky',
    'Order payment capture' => 'Stržení platby objednávky',
    'Order payment refund' => 'Vrácení platby objednávky',
    'Awaiting capture' => 'Čeká na stržení platby',
    'Reset your password on {{ config("store_name") }}' => 'Obnovte své heslo v obchodě {{ config("store_name") }}',
    'Search' => 'Vyhledávání',
    'Your %store activation code' => 'Váš aktivační kód pro {{ config("store_name") }}',
    'Your account information on {{ config("store_name") }} has been changed.' => 'Informace o účtu v obchodě {{ config("store_name") }} byly změněny.',
    'Your order {{ order_ref }} at {{ config("store_name") }}' => 'Vaše objednávka {{ order_ref }} v obchodě {{ config("store_name") }}',
    'Your subscription to %store newsletter' => 'Váš odběr novinek z obchodu {{ config("store_name") }}',
    'Promotion' => 'Akce',
    'Newness' => 'Novinka',
    'Your order {{ order_ref }} has been shipped' => 'Vaše objednávka {{ order_ref }} byla odeslána',
    'Partially shipped' => 'Částečně odesláno',
    'Availability' => 'Dostupnost',
    'Customer rating' => 'Hodnocení zákazníků',
    'Price' => 'Cena',
    'Configuration background jobs' => 'Konfigurace úloh na pozadí',
    'Low stock on {{ config("store_name") }}' => 'Nízký stav zásob na {{ config("store_name") }}',
    '{{ report_title }}: {{ period_start }} to {{ period_end }}' => '{{ report_title }}: od {{ period_start }} do {{ period_end }}',
    'Hello,<br><br>{{ report_title }}<br><br>Period: from {{ period_start }} to {{ period_end }}<br>Export: {{ export_title }}<br>{% if is_empty %}<br>Nothing to report for this period: no data, so no file is attached.{% else %}{% if summary %}<br>{% for line in summary %}{{ line.label }}: {{ line.value }}<br>{% endfor %}{% endif %}{% if attachment_name %}<br>The complete file is attached: {{ attachment_name }}{% elseif download_url %}<br>Download the report: {{ download_url|raw }}<br>This link expires on {{ download_expires_at }}.{% endif %}{% endif %}' => 'Hello,<br><br>{{ report_title }}<br><br>Period: from {{ period_start }} to {{ period_end }}<br>Export: {{ export_title }}<br>{% if is_empty %}<br>Nothing to report for this period: no data, so no file is attached.{% else %}{% if summary %}<br>{% for line in summary %}{{ line.label }}: {{ line.value }}<br>{% endfor %}{% endif %}{% if attachment_name %}<br>The complete file is attached: {{ attachment_name }}{% elseif download_url %}<br>Download the report: {{ download_url|raw }}<br>This link expires on {{ download_expires_at }}.{% endif %}{% endif %}',
    '<p>Hello,</p><p><strong>{{ report_title }}</strong></p><p>Period: from {{ period_start }} to {{ period_end }}<br>Export: {{ export_title }}</p>{% if is_empty %}<p>Nothing to report for this period: no data, so no file is attached.</p>{% else %}{% if summary %}<ul>{% for line in summary %}<li>{{ line.label }}: <strong>{{ line.value }}</strong></li>{% endfor %}</ul>{% endif %}{% if attachment_name %}<p>The complete file is attached: {{ attachment_name }}</p>{% elseif download_url %}<p><a href="{{ download_url }}">Download the report</a><br>This link expires on {{ download_expires_at }}.</p>{% endif %}{% endif %}' => '<p>Hello,</p><p><strong>{{ report_title }}</strong></p><p>Period: from {{ period_start }} to {{ period_end }}<br>Export: {{ export_title }}</p>{% if is_empty %}<p>Nothing to report for this period: no data, so no file is attached.</p>{% else %}{% if summary %}<ul>{% for line in summary %}<li>{{ line.label }}: <strong>{{ line.value }}</strong></li>{% endfor %}</ul>{% endif %}{% if attachment_name %}<p>The complete file is attached: {{ attachment_name }}</p>{% elseif download_url %}<p><a href="{{ download_url }}">Download the report</a><br>This link expires on {{ download_expires_at }}.</p>{% endif %}{% endif %}',
    'Payment failed for your subscription {{ subscription_ref }} on {{ config("store_name") }}' => 'Platba za vaše předplatné {{ subscription_ref }} na {{ config("store_name") }} se nezdařila',
    '{% if recipient == "shop" %}Subscription {{ subscription_ref }} suspended after {{ failure_count }} failed charges{% else %}Your subscription {{ subscription_ref }} on {{ config("store_name") }} is suspended{% endif %}' => '{% if recipient == "shop" %}Předplatné {{ subscription_ref }} pozastaveno po {{ failure_count }} neúspěšných platbách{% else %}Vaše předplatné {{ subscription_ref }} na {{ config("store_name") }} je pozastaveno{% endif %}',
    'Your subscription {{ subscription_ref }} on {{ config("store_name") }} is cancelled' => 'Vaše předplatné {{ subscription_ref }} na {{ config("store_name") }} bylo zrušeno',
    'Join {{ company_name }} on {{ config("store_name") }}' => 'Připojte se k {{ company_name }} na {{ config("store_name") }}',
    'New quote request {{ quote_ref }} on {{ config("store_name") }}' => 'Nový požadavek na nabídku {{ quote_ref }} na {{ config("store_name") }}',
    'Your quote {{ quote_ref }} on {{ config("store_name") }}' => 'Vaše nabídka {{ quote_ref }} na {{ config("store_name") }}',
    'Counter-proposal on quote {{ quote_ref }} on {{ config("store_name") }}' => 'Protinávrh k nabídce {{ quote_ref }} na {{ config("store_name") }}',
    'Quote {{ quote_ref }} accepted on {{ config("store_name") }}' => 'Nabídka {{ quote_ref }} přijata na {{ config("store_name") }}',
    'Quote {{ quote_ref }} rejected on {{ config("store_name") }}' => 'Nabídka {{ quote_ref }} zamítnuta na {{ config("store_name") }}',
    'Order approval request sent to the approvers of a company' => 'Žádost o schválení objednávky odeslaná schvalovatelům firmy',
    'Order approval requested by {{ requester_name }} on {{ config("store_name") }}' => 'Žádost o schválení objednávky od {{ requester_name }} v {{ config("store_name") }}',
    'Decision on an order approval request, sent to the buyer who asked' => 'Rozhodnutí o žádosti o schválení objednávky odeslané kupujícímu',
    '{% if status == "accepted" %}Your order on {{ config("store_name") }} is approved{% elseif status == "rejected" %}Your order on {{ config("store_name") }} is declined{% else %}Your order approval request on {{ config("store_name") }} is closed{% endif %}' => '{% if status == "accepted" %}Vaše objednávka v {{ config("store_name") }} je schválena{% elseif status == "rejected" %}Vaše objednávka v {{ config("store_name") }} byla zamítnuta{% else %}Vaše žádost o schválení objednávky v {{ config("store_name") }} je uzavřena{% endif %}',
    'Reminder sent to the approvers of a company before an order approval request expires' => 'Připomínka odeslaná schvalovatelům firmy před vypršením žádosti o schválení objednávky',
    'An order approval request expires soon on {{ config("store_name") }}' => 'Žádost o schválení objednávky v {{ config("store_name") }} brzy vyprší',
    'Format of the reference of a supplier order, a printf pattern for its sequence number (PO%08d when invalid)' => 'Formát čísla objednávky u dodavatele, vzor printf pro jeho pořadové číslo (PO%08d, pokud je neplatný)',
    'Days of past sales the replenishment forecast averages (90 when invalid)' => 'Počet dní minulých prodejů, z nichž prognóza doplnění počítá průměr (90, pokud je neplatný)',
    'Days of sales a replenishment order covers after its delivery (30 when invalid)' => 'Počet dní prodejů, které objednávka doplnění pokryje po dodání (30, pokud je neplatný)',
    'How the replenishment forecasts the sales: simple (the average of the last days) or seasonal (the same period a year earlier, scaled by the trend), simple when invalid' => 'Způsob prognózy prodejů pro doplnění: simple (průměr posledních dní) nebo seasonal (stejné období loni, upravené o vývoj), simple, pokud je neplatný',
    'Days of forecast sales a stock may cover before the overstock report lists it (180 when invalid)' => 'Počet dní předpokládaných prodejů, které smí zásoba pokrýt, než ji zpráva o nadměrných zásobách uvede (180, pokud je neplatný)',
    'Lead time in days counted for an article when neither its supplier link nor its supplier has one, 0 for a delivery the same day (7 when invalid)' => 'Dodací lhůta ve dnech počítaná pro položku, když ji nemá ani její vazba na dodavatele, ani dodavatel, 0 pro dodání ve stejný den (7, pokud je neplatná)',
    'Days of sales kept as a safety margin on top of the lead time when the supplier sets none, 0 for no margin (0 when invalid)' => 'Počet dní prodejů držených jako bezpečnostní rezerva nad dodací lhůtu, když ji dodavatel nestanoví, 0 pro žádnou rezervu (0, pokud je neplatný)',
    'Purchase order sent to a supplier' => 'Objednávka odeslaná dodavateli',
    'Purchase order {{ supplier_order_ref }} from {{ config("store_name") }}' => 'Objednávka {{ supplier_order_ref }} od {{ config("store_name") }}',
    'VAT a consumer of another member state pays: per_country_rules (the tax rules of the delivery country), national (the VAT of the shop country) or one_stop_shop (the VAT of the consumer country), per_country_rules when invalid' => 'DPH, kterou platí spotřebitel z jiného členského státu: per_country_rules (daňová pravidla země doručení), national (DPH země obchodu) nebo one_stop_shop (DPH země spotřebitele), per_country_rules, pokud je neplatná',
    'Yearly amount excluding VAT of the sales to consumers of other member states above which the one-stop shop is due (10000 when invalid)' => 'Roční částka bez DPH prodejů spotřebitelům z jiných členských států, nad kterou se uplatní jednotné kontaktní místo (10000, pokud je neplatná)',
    'Acting on behalf of a customer' => 'Jednání jménem zákazníka',
    'Log of the actions on behalf of customers' => 'Záznam akcí jménem zákazníků',
    'Message sent to the customer when an administrator places an order on their behalf' => 'Zpráva odeslaná zákazníkovi, když administrátor zadá objednávku jeho jménem',
    'Order {{ order_ref }} placed on your behalf on {{ config("store_name") }}' => 'Objednávka {{ order_ref }} zadaná vaším jménem v {{ config("store_name") }}',
    'Your order {{ order_ref }} on {{ config("store_name") }} is waiting for its payment' => 'Vaše objednávka {{ order_ref }} v {{ config("store_name") }} čeká na platbu',
];
