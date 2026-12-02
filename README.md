# Magento 2 Khipu Plugin

khipu payment gateway Magento 2 plugin, version 2.8.1.

Requires PHP 8.1 or later and Magento 2.4.4 or later.

Tested on Magento 2.4.8 with PHP 8.3.

You can sign up for khipu account at <https://khipu.com>

## Install via Composer

You can install the khipu plugin via [Composer](http://getcomposer.org/). Run the following command in your terminal:

1. Go to your Magento 2 root folder.

2. Enter following commands to install plugin:

    ```bash
    composer require khipu/magento2-khipu
    ```

   Wait while dependencies are updated.

3. Enter following commands to enable plugin:

    ```bash
    php bin/magento module:enable Khipu_Payment --clear-static-content
    php bin/magento setup:upgrade
    php bin/magento setup:di:compile
    php bin/magento setup:static-content:deploy
    php bin/magento cache:flush 
    ```

   (`setup:static-content:deploy` is only needed in production mode.)

4. Enable and configure Khipu plugin in Magento Admin under `Stores / Configuration / Sales / Payment Methods / Khipu`.


## Install via FTP

> Check first that the store runs PHP 8.1 or later (`php -v`). Composer verifies it automatically; a manual copy does not, and on an older PHP the checkout stops working.

1. Copia y descomprime el archivo en la carpeta de plugins de Magento
2. Enter following commands to enable plugin:

    ```bash
    php bin/magento module:enable Khipu_Payment --clear-static-content
    php bin/magento setup:upgrade
    php bin/magento setup:di:compile
    php bin/magento setup:static-content:deploy
    php bin/magento cache:flush 
    ```

   (`setup:static-content:deploy` is only needed in production mode.)

4. Enable and configure Khipu plugin in Magento Admin under `Stores / Configuration / Sales / Payment Methods / Khipu`.

## One button per payment method (2.8.0)

> **Upgrading to 2.8.0:** after updating, go to `Stores / Configuration / Sales / Payment Methods / Khipu` and press **Conectar** to get one button per payment method. Until then the checkout keeps the single Khipu button of 2.7.x (including the embedded payment if it was enabled), so the store keeps charging.
>
> (Después de actualizar a 2.8.0, entra a Stores › Configuration › Sales › Payment Methods › Khipu y aprieta Conectar para tener un botón por medio de pago. Hasta entonces el checkout mantiene el botón único de Khipu de 2.7.x, así que la tienda sigue cobrando.)

- Enter your API key, merchant id and secret and press **Conectar**; it saves the credentials itself. The API key and the secret are shown masked (`******`); leave them as they are to keep the stored values. The plugin reads the payment methods enabled in your Khipu account and fills a table in the same screen.
- The checkout shows one button per active payment method. Each row of the table has an active switch, the method's name (shown in the checkout as "Khipu - {name}", for example "Khipu - Transferencia simplificada") and a mode (`embedded` or `redirect`). On the first **Conectar** of an account every method starts active. After that, a method Khipu enables later in your account is added by **Conectar** switched off and marked "Nuevo, sin habilitar": it is not shown in the checkout, and cannot be forced through a direct request, until you switch it on and save. Pressing **Conectar** again never changes the rows you already configured. A method that disappears from your account leaves the table; if it comes back, it is new again. If you change the Merchant_ID, the checkout falls back to the single Khipu button until you press **Conectar** again. If you switch every method off, Khipu is hidden. Orders created without a method (for example through REST or GraphQL) use the only active method that fits the order total; if there are several or none, the order is rejected and a method has to be picked, so a method you switched off can never be paid.
- Embedded mode (Khipu modal inside the checkout, KWS) is available for simplified transfer (`SIMPLIFIED_TRANSFER`) and for QR payments (`LIGOPAY` in Peru, `NAVE` in Argentina); each of those rows has its own "Embebido" switch. Embedded is the default for every row that supports it; redirect is an option you can turn on per row. When a store updates to 2.8.1, its QR rows are switched to embedded once (2.8.0 saved them as redirect without giving a choice); after that, a row you set to redirect stays on redirect. The simplified transfer row keeps the mode you had. Regular transfer is not part of Khipu web: its row has no switch and always redirects to Khipu's payment page. Direct debit (`DIRECT_DEBIT`) is not offered, even if the account has it. Simplified transfer is always listed first; the other methods keep the order Khipu returns.
- The charge is created for the method the customer picked (`mandatory_payment_method`), in embedded and in redirect mode, so Khipu goes straight to the banks or to the QR. Regular transfer is the exception: it is created without that restriction and the customer is sent to its own page (`transfer_url`).
- If the Khipu modal cannot be loaded, the customer is sent to the method's page on Khipu instead of losing the order. If the modal ends with an error and Khipu gives no exit page, the customer goes back to the cart, like after abandoning the payment, and sees a single message there that depends on the real state of the charge (see the last item of this list).
- LigoPay is not offered when the order total is above 500 PEN (a fixed limit Ligo applies to all its QR codes; it cannot be changed): the row is hidden in the checkout and the order is rejected if the total changed after it was picked.
- In Peru (PEN), regular transfer is only offered when the order total is above 500 PEN, whether or not the account has LigoPay. Khipu splits payments by amount before showing the payment page: at 500 PEN or less it would open LigoPay even when the customer picked regular transfer. The row is hidden in the checkout and the order is rejected if the total changed after it was picked. Other currencies are not affected.
- The old "Pago embebido" switch and the "title" field were removed from the admin; titles are now per method in the table. Their saved values are still used by the single button until you press **Conectar**.
- Webhook notifications are rejected (HTTP 401) unless their `X-Khipu-Signature` matches the store's secret, and calls to the Khipu API verify TLS certificates.
- An order never gets two Khipu charges: if it already has a pending one (double click, reload, retry), it is reused; if it is already paid, the customer goes to the success page. A repeated notification for an already registered payment is acknowledged without invoicing or emailing again. A notification for a charge other than the one stored in the order is accepted only if Khipu confirms, with the store's credentials, that the charge is paid and belongs to that order, amount and currency; otherwise it is rejected and the order is not touched. When it is accepted, the stored charge is deleted in Khipu (same state check as on cancel) so the customer cannot pay twice. A payment reported for an order that is already paid is not invoiced again; a note asks the merchant to check for a double payment. Notifications for the same order are processed one at a time (a database lock per order); if the lock cannot be taken within 10 seconds the plugin answers 503 and Khipu retries. The notification token is compared in constant time and an empty token never matches.
- Before reusing or cancelling a stored Khipu charge the plugin asks Khipu for its state and decides by the HTTP code: a charge that the configured account does not recognise (400: it belongs to another account, for example after switching the store's credentials, or it does not exist) is dropped, with a note on the order, so a new charge can be created or the order cancelled; when Khipu cannot say (rejected credentials, 404, 429, 5xx, no answer) nothing is created or cancelled.
- Requires the Magento_Csp module. The plugin ships `etc/csp_whitelist.xml` with js.khipu.com and the hosts KWS uses.
- When a customer abandons the payment (closes the Khipu modal or comes back from Khipu without paying), the plugin first deletes the charge in Khipu and only then cancels the order, restores the cart and shows a notice. If Khipu does not allow it (for example, the charge is already paid), the order stays pending and the customer sees a warning.
- Cancelling a Khipu order in the admin (or through the API) also deletes its pending charge in Khipu, with the same check of the charge's state first. The cancellation always goes through; if the charge could not be deleted (it is already paid, or Khipu did not answer), a note on the order says so.
- If Khipu reports a payment for an order that is already cancelled or closed, the order is not invoiced, its state does not change and stock is not touched. A note on the order (once per payment) tells the merchant to review it, and the notification is acknowledged so Khipu does not retry it. The same goes for a double payment. In both cases a major notice also appears in the admin notifications (the bell), once per payment, with a link to the order and without the payer's data.

## Changelog

### 2.8.1

- Embedded mode (Khipu modal inside the checkout) now also works for QR payments: LigoPay (Peru) and NAVE (Argentina). Each of those rows has its own "Embebido" switch. Embedded is the default: new QR rows start embedded, and on update the QR rows saved by 2.8.0 are switched to embedded once. Redirect is an option you can turn on per row. Regular transfer always redirects.
- LigoPay is hidden when the order total is above 500 PEN, the fixed limit Ligo applies to its QR codes.
- Regular transfer is hidden in Peru (PEN) when the order total is 500 PEN or less: at those amounts Khipu opened LigoPay instead. Other currencies are not affected.
- A payment method that Khipu enables in your account after you connected is no longer shown in the checkout by itself: **Conectar** adds it switched off and marked "Nuevo, sin habilitar", and you decide whether to offer it. Rows you already had keep their state.
- Fixed: regular transfer could end in "no payment methods available" in Peru. Its charge is no longer restricted to one method and the customer goes to the regular transfer page.
- If the Khipu modal cannot be loaded, the customer is sent to the method's page on Khipu. If the modal ends with an error, the customer goes back to the cart and sees one message there, according to the real state of the charge: the order was cancelled and they can try again, or the payment could not be cancelled and, if they already paid, the confirmation will arrive by email.
- After an abandoned payment the customer sees a notice in the cart saying the order was cancelled.
- Fixed: a stored Khipu charge that the configured account does not recognise (for example after switching the store's credentials) no longer blocks the order: a new charge is created, or the order can be cancelled. When Khipu cannot tell the state of a charge (rejected API key, 404, 429, 5xx, no answer), nothing is created or cancelled.
- Before deleting a charge on cancel, the plugin asks Khipu for its state: a paid charge is never cancelled, and an already deleted or expired one cancels the order without a delete call.
- Fixed: a cancelled order that later received Khipu's payment notification was invoiced and moved to complete. Now it stays cancelled and gets a note for the merchant (once per payment); the notification is acknowledged.
- Cancelling a Khipu order in the admin or through the API now deletes its pending charge in Khipu, so the customer can no longer pay it. The cancellation is never blocked; if the charge could not be deleted, a note on the order says so.
- Fixed: the payment notification did not compare its charge with the one stored in the order. A different charge is now accepted only if Khipu confirms it is paid and belongs to that order, amount and currency (the order gets a note saying it was paid with a previous charge, and the stored charge is deleted in Khipu so it cannot be paid too); otherwise the notification is rejected.
- A notification for a previous charge of the order (each charge has its own token) is no longer rejected by the token check; Khipu's answer decides. When Khipu cannot be asked or the charge is still being verified, the plugin answers 503 so Khipu retries later.
- The payer's data from the payment notification (name, email, personal identifier, bank account number) and the charge subject and body are no longer stored, neither in the order history nor in the capture transaction. The history keeps the charge id, amount, currency, status, payment method and bank.
- If Khipu reports a second payment for an order that is already paid, the order is not invoiced again: a note (once per payment) asks the merchant to check whether the customer paid twice, and the notification is acknowledged.
- Fixed: two notifications for the same order arriving at the same time could invoice it twice. They are now processed one at a time (a lock per order, and the order is loaded inside the lock); if the lock is busy for more than 10 seconds the plugin answers 503 and Khipu retries.
- A payment on a cancelled order and a double payment now also leave a major notice in the admin notifications (once per payment), with a link to the order. The notice has the order number, charge id, amount and currency, never the payer's data.
- The notification token (`custom`) is now generated with a cryptographic generator (`random_bytes`, same 32-character format), compared in constant time (`hash_equals`), and an empty or missing token is always rejected.
- Orders without a payment method (REST or GraphQL checkouts that do not send it) can no longer be paid with a method switched off in the table: the only active method that fits the total is used, and if there are several or none the order is rejected until a method is picked.
- The capture transaction (`khipu_raw_notification`) now keeps only an allowlist of the notification's fields (charge id, receiver, order, amount, discount, currency, payment method, bank and conciliation data). Any field Khipu adds later, the `custom` token and the receipt URL (Khipu's receipt page shows the payer) are not stored.
- The API Key and the Secret are now masked in the admin (`******`, like a password field); the Merchant_ID stays visible. Saving the form without touching them keeps the stored values; typing a new value replaces it; emptying the field removes it. **Conectar** uses the stored values when the fields still show `******`. The credentials are still stored as before (not encrypted), so nothing changes for stores that update or roll back.
- **Security fix:** the Khipu payment block of the admin order view printed the order history without escaping, so a crafted payer name could run script in the admin (XSS). It is escaped now.
- **Orders from 2.8.0 and earlier** still keep the payer's data (name, email, personal identifier, bank account number) in their order history and in the capture transaction (`khipu_raw_notification`): 2.8.1 stops storing it for new payments but does not change what is already saved.

> **Upgrading to 2.8.1:** run `php bin/magento setup:upgrade` after updating. It switches the QR rows (LigoPay, NAVE) of your payment methods table to embedded, once. If you prefer redirect for a QR row, turn its "Embebido" switch off in `Stores / Configuration / Sales / Payment Methods / Khipu` and save; that choice is kept from then on.
>
> (Después de actualizar a 2.8.1 corre `php bin/magento setup:upgrade`. Pasa a Embebido, una sola vez, las filas de QR (LigoPay, NAVE) de la tabla de medios de pago. Si prefieres redirección para una fila de QR, apaga su switch «Embebido» en la configuración de Khipu y guarda; esa elección se mantiene.)
