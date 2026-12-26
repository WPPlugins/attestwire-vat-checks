=== Attestwire VAT Checks ===
Contributors: attestwire
Tags: woocommerce, vat, vies, vat validation, invoices
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 1.4.1
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Review billing details before creating a WooCommerce invoice. Check EU VAT numbers and let Attestwire retry when VIES is down.

== Description ==

Catch missing customer details before you send a PDF or e-invoice. Open a WooCommerce order and expand **Invoice details** under **Billing** to see which fields need attention. This local review is free and needs no API key.

Save your changes. If the plugin previously recorded an empty field, reopen **Invoice details** to see which fields you filled in. Check those values before sending the invoice. A paid order alone cannot confirm that a buyer accepted the invoice.

If you need to verify an EU VAT number, start a check from the order. If the European Commission’s VAT service (VIES) is down, Attestwire tries again in the background. You can leave the page. When a result is ready, you’ll find a dated record under **Billing**.

* Check one order or catch up on up to 50 at a time.
* Turn on automatic checks after payment if you’d like us to handle the next order too.
* See which orders need your attention and how many received an answer after a retry.
* Download the evidence for one order or several together.

Already using a VAT plugin? Keep your existing checkout. Attestwire can read a VAT number that your plugin saves in an order field. It leaves taxes, payments and order status unchanged. It cannot unblock a checkout that another plugin has stopped.

Attestwire is an independent provider. The European Commission operates VIES and does not sponsor this plugin.

== Installation ==

Upgrading from the earlier direct download? Deactivate the old plugin first. After activation, check your saved settings under **WooCommerce > Attestwire VAT Checks**. Deactivation turns off optional installation reporting.

1. Activate WooCommerce, then install and activate Attestwire VAT Checks.
2. Open **WooCommerce > Orders**, select an order and expand **Invoice details** under **Billing**. Review the name, street, city and country. We also flag an empty postal code for German addresses. Save any changes and reopen the order to check them.

= Verify VAT numbers with VIES (optional) =

When you request a check, Attestwire sends the VAT number to the EU service. A valid or invalid answer uses one document from your allowance. Retries and unavailable results use none. You can keep reviewing billing details locally without connecting.

1. Open **WooCommerce > Attestwire VAT Checks** and [get a free API key](https://attestwire.com/pricing?setup=woocommerce&via=woocommerce_docs#keyform). Enter your email, select **Create my free API key** and copy the key.
2. Paste your secret key and select **Connect and test**. You’ll see your remaining allowance. The test is free.

Your key includes a free monthly allowance. If you need more checks, you can [compare plans](https://attestwire.com/pricing).

= Check your first order =

Open an order with a VAT number, including its country prefix. Under **Order actions**, select **Check VAT with Attestwire** and apply the action. Refresh the order page to see the result under **Billing**.

The plugin detects common VAT fields automatically. If your store uses another field or two fields disagree, enter the field name under **VAT field** and select **Connect and test**.

= Check several orders =

In **WooCommerce > Orders**, select up to 50 orders and choose **Check VAT with Attestwire** from the bulk actions. We skip orders with a current verdict, a check already in progress or no usable VAT number.

= Keep a copy =

Choose **Download evidence** under Billing, or select orders and choose **Download Attestwire evidence** from the bulk actions. You’ll get a JSON file with the available records. Keep it private. A new check replaces the previous record, so download it first if you need a copy.

== Frequently Asked Questions ==

= Can I use this with PDF Invoices & Packing Slips for WooCommerce? =

Yes. We look for the dedicated VAT number field used by WP Overnight 6.0.2. Generic checkout and company registration fields are excluded from automatic detection. If you have enabled automatic checks, newly detected VAT numbers on future paid orders can now be sent for verification.

The local review looks at saved order fields. It does not create or validate a PDF or XML file. Check the final invoice against your customer’s instructions, especially the buyer reference. An order number may differ from the routing number (Leitweg-ID) the buyer requested for XRechnung.

= What stays in my store? =

From version 1.4, when you save billing details or change order status, the plugin remembers which required billing fields were empty. We track missing postal codes only for German addresses. Changing the country away from Germany clears that reminder. Other flags stay with the order until deletion. The plugin does not save a copy of the old values or send these flags or payment results to Attestwire. VAT verification is a separate service.

= What does “unavailable” mean? =

VIES could not give us an answer. You can try again later. Each valid or invalid answer collected by the plugin uses one document. Unavailable results and retries use no allowance.

= Can I check VAT numbers automatically? =

Yes. Select **Check VAT automatically after payment** and save with **Connect and test**. This applies to future payment completions. Use bulk actions for earlier orders.

= What if a check stays pending? =

Keep WP-Cron or your server’s scheduled task running. Look under **WooCommerce > Status > Scheduled Actions** for failed tasks. If you correct a VAT number, start a new check from the order.

= Where is my key stored? =

The plugin encrypts your key in the WordPress database using PHP OpenSSL and your site’s authentication salt. If your salts change, paste the key again. You can also set ATTESTWIRE_API_KEY in wp-config.php. Existing ATTESTWIRE_VAT_FIELD and ATTESTWIRE_AUTO_VIES settings take precedence.

== External services ==

We run Attestwire. Before connecting, review our [privacy policy](https://attestwire.com/privacy#vat-jobs) and [terms](https://attestwire.com/terms). Make sure you have permission to share VAT numbers.

**Connect and test** sends your key to Attestwire to verify access and retrieve your allowance. We use the integration name and your existing account to count WooCommerce connections, completed checks and first purchases over 120 days. Select **Private mode** and save to exclude new activity from these reports.

When you request a check or an automatic check runs, the plugin sends your API key, the VAT number and a random job ID to Attestwire. We send the VAT number to [EU VIES](https://ec.europa.eu/taxation_customs/vies/) for validation, including retries. See the [European Commission’s privacy policy](https://commission.europa.eu/privacy-policy-websites-managed-european-commission_en).

Encrypted jobs expire after 24 hours. Your store keeps evidence in private order data until you start a new check or delete the order. Apply your store’s retention policy. Deactivate the plugin to stop new checks.

= Optional installation reporting =

You can help us improve setup by sharing a random installation ID. This is off by default. Checks work either way.

If you choose **Yes, share installation data**, the ID goes to Attestwire with your key and subsequent checks. We link its hash to your account for up to 120 days to count connections, first results and purchases by installation. **Stop sharing** stops reporting and requests deletion of that link. Deactivating the plugin does the same.

== Changelog ==

= 1.4.1 =
* Renamed the plugin to Attestwire VAT Checks. Existing settings and order records carry over.

= 1.4.0 =
* See which billing fields you filled in after saving. See when WooCommerce marks an order paid, separately from invoice acceptance.

= 1.3.0 =
* Review billing fields on the order without connecting an account.
* Detect the dedicated WP Overnight VAT number field. Automatic checks include this field if enabled.

= 1.2.0 =
* Connect and test a key in WooCommerce, detect VAT fields and choose automatic checks.
* Check selected orders, review results and download evidence.
* Added account reporting and private mode.

= 1.1.0 =
* Added setup instructions and optional installation reporting.

= 1.0.0 =
* Added VAT checks and dated evidence to WooCommerce orders.
