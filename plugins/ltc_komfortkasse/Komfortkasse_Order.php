<?php

/**
 * Komfortkasse Order Class
 * in KK, an Order is an Array providing the following members:
 * number, date, email, customer_number, payment_method, amount, currency_code, exchange_rate, language_code
 * status: data type according to the shop system
 * delivery_ and billing_: _firstname, _lastname, _company, _street, _postcode, _city, _countrycode
 * products: an Array of item numbers
 * @version 1.11.1-xtc4/5/6
 */
class Komfortkasse_Order
{

    // comma separated value -> trimmed, non-empty parts
    private static function csvParts($csv)
    {
        $parts = array ();
        foreach (explode(',', str_replace('"', '', (string) $csv)) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $parts [] = $part;
            }
        }
        return $parts;
    }

    // IDs for an SQL IN clause, cast to int
    private static function intList($csv)
    {
        $ids = array_map('intval', self::csvParts($csv));
        return empty($ids) ? '0' : implode(',', $ids);
    }

    // open order IDs of one shop for one payment type: status IDs cast to int, payment codes as bound parameters
    private static function getOpenIDsFor($statusCsv, $paycodesCsv, $store_id)
    {
        global $db;
        $ret = array ();
        $paycodes = self::csvParts($paycodesCsv);
        if (empty($paycodes)) {
            return $ret;
        }

        $sql = "select orders_id from " . TABLE_ORDERS . " where orders_status in (" . self::intList($statusCsv) . ") and ( ";
        $sql .= implode(' or ', array_fill(0, count($paycodes), " payment_code like ? "));
        $sql .= " ) and shop_id=" . (int) $store_id;
        $rs = $db->execute($sql, $paycodes);

        while ( !$rs->EOF ) {
            $f = $rs->fields;
            $ret [] = $f ['orders_id'];
            $rs->moveNext();
        }
        return $ret;
    }

    // return all order numbers that are "open" and relevant for transfer to kk
    public static function getOpenIDs()
    {
        global $db;
        $ret = array ();

        $sql_stores = "select shop_id from " . TABLE_MANDANT_CONFIG . " where shop_status=1";
        $param_store_ids = Komfortkasse_Config::getRequestParameter('s');
        if ($param_store_ids != '')
            $sql_stores .= " and shop_id in (" . self::intList($param_store_ids) . ")";

        $rs_stores = $db->execute($sql_stores);

        while ( !$rs_stores->EOF ) {
            $f_stores = $rs_stores->fields;
            $store_id = $f_stores ['shop_id'];
            $store_id_order = [ ];
            $store_id_order ['store_id'] = $store_id;

            if (!Komfortkasse_Config::isActive(Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_export, $store_id_order))) {
                $rs_stores->moveNext();
                continue;
            }

            if (Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open, $store_id_order) != '' && Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods, $store_id_order) != '') {
                $ret = array_merge($ret, self::getOpenIDsFor(Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open, $store_id_order), Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods, $store_id_order), $store_id));
            }

            if (Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_invoice, $store_id_order) != '' && Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_invoice, $store_id_order) != '') {
                $ret = array_merge($ret, self::getOpenIDsFor(Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_invoice, $store_id_order), Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_invoice, $store_id_order), $store_id));
            }

            if (Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_cod, $store_id_order) != '' && Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_cod, $store_id_order) != '') {
                $ret = array_merge($ret, self::getOpenIDsFor(Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_cod, $store_id_order), Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_cod, $store_id_order), $store_id));
            }

            $rs_stores->moveNext();
        }
        return $ret;

    }


    public static function getOrder($number)
    {
        // order numbers are numeric orders_id values; anything else is not an order of this shop
        $number = trim((string) $number);
        if ($number === '' || !preg_match('/^[0-9]+$/', $number)) {
            return null;
        }

        $order = new order((int) $number, -1);
        if (empty($number) || empty($order) || $number != $order->order_data ['orders_id']) {
            return null;
        }

        $ret = array ();
        $ret ['store_id'] = $order->order_data ['shop_id'];
        $ret ['number'] = $order->order_data ['orders_id'];
        $ret ['status'] = $order->order_data ['orders_status_id'];
        $ret ['status_name'] = $order->order_data ['orders_status'];
        $ret ['date'] = $order->order_data ['date_purchased'];
        $ret ['email'] = $order->order_data ['customers_email_address'];
        // customer number of the shop, else the customer ID (guest orders: none)
        $ret ['customer_number'] = !empty($order->order_data ['customers_cid']) ? $order->order_data ['customers_cid'] : (!empty($order->order_data ['customers_id']) ? $order->order_data ['customers_id'] : null);
        $ret ['payment_method'] = $order->order_data ['payment_code'];
        $ret ['payment_name'] = $order->order_data ['payment_name'];
        $ret ['amount'] = $order->order_total ['total'] ['plain'];
        $ret ['currency_code'] = $order->order_data ['currency_code'];
        $ret ['exchange_rate'] = $order->order_data ['currency_value'];
        $ret ['language_code'] = $order->order_data ['language_code'] . '-' . $order->order_data ['billing_country_code'];
        $ret ['delivery_firstname'] = html_entity_decode($order->order_data ['delivery_firstname']);
        $ret ['delivery_lastname'] = html_entity_decode($order->order_data ['delivery_lastname']);
        $ret ['delivery_company'] = html_entity_decode(trim($order->order_data ['delivery_company'] . ' ' . $order->order_data ['delivery_company_2'] . ' ' . $order->order_data ['delivery_company_3']));
        $ret ['delivery_street'] = html_entity_decode(trim($order->order_data ['delivery_street_address'] . ' ' . $order->order_data ['delivery_address_addition']));
        $ret ['delivery_postcode'] = $order->order_data ['delivery_postcode'];
        $ret ['delivery_city'] = html_entity_decode($order->order_data ['delivery_city']);
        $ret ['delivery_countrycode'] = $order->order_data ['delivery_country_code'];
        $ret ['delivery_phone'] = html_entity_decode($order->order_data ['delivery_phone']);
        $ret ['billing_firstname'] = html_entity_decode($order->order_data ['billing_firstname']);
        $ret ['billing_lastname'] = html_entity_decode($order->order_data ['billing_lastname']);
        $ret ['billing_company'] = html_entity_decode(trim($order->order_data ['billing_company'] . ' ' . $order->order_data ['billing_company_2'] . ' ' . $order->order_data ['billing_company_3']));
        $ret ['billing_street'] = html_entity_decode(trim($order->order_data ['billing_street_address'] . ' ' . $order->order_data ['billing_address_addition']));
        $ret ['billing_postcode'] = $order->order_data ['billing_postcode'];
        $ret ['billing_city'] = html_entity_decode($order->order_data ['billing_city']);
        $ret ['billing_countrycode'] = $order->order_data ['billing_country_code'];
        $ret ['billing_phone'] = html_entity_decode($order->order_data ['billing_phone']);

        $order_products = $order->order_products;
        foreach ($order_products as $product) {
            if ($product ['products_model']) {
                $ret ['products'] [] = html_entity_decode($product ['products_model']);
            } else {
                $ret ['products'] [] = html_entity_decode($product ['products_name']);
            }
        }

        if (file_exists(_SRV_WEBROOT . 'plugins/xt_orders_invoices/classes/class.xt_orders_invoices.php')) {
            require_once _SRV_WEBROOT . 'plugins/xt_orders_invoices/classes/class.xt_orders_invoices.php';
            if (class_exists('xt_orders_invoices')) {
                $xti = new xt_orders_invoices();
                if ($xti->isExistByOrderId($number) && !$xti->isExistByOrderIdCanceled($number)) {
                    $data = $xti->getOrderData($number);
                    $newest = null;
                    foreach ($data as $invoice) {
                        $ret ['invoice_number'] [] = $invoice ['invoice_number_with_prefix'];
                        $issued = strtotime($invoice ['invoice_issued_date']);
                        // date of the newest invoice
                        if ($issued !== false && ($newest === null || $issued > $newest))
                            $newest = $issued;
                    }
                    if ($newest !== null)
                        $ret ['invoice_date'] = date('d.m.Y', $newest);
                }
            }
        }

        return $ret;

    }


    public static function updateOrder($order, $status, $callbackid)
    {
        $order = new order($order ['number'], -1);
        $order->_updateOrderStatus($status, '', 'true', 'false', 'komfortkasse', $callbackid);

        // order status, comments, send mail, send comments, username, callback id
    }


    public static function getInvoicePdfPrepare()
    {

    }


    public static function getInvoicePdf($invoiceNumber, $orderNumber)
    {
        if ($invoiceNumber) {
            if (file_exists(_SRV_WEBROOT . 'plugins/xt_orders_invoices/classes/class.xt_orders_invoices.php')) {
                require_once _SRV_WEBROOT . 'plugins/xt_orders_invoices/classes/class.xt_orders_invoices.php';
                if (class_exists('xt_orders_invoices')) {
                    global $db;

                    $invoice = $db->Execute("SELECT i.invoice_id FROM " . TABLE_ORDERS_INVOICES . " AS i WHERE i.orders_id=? and concat(i.invoice_prefix, i.invoice_number)=?", array ($orderNumber,$invoiceNumber
                    ));
                    if (!$invoice->RecordCount())
                        return;
                    $id = $invoice->fields ['invoice_id'];
                    if (!$id)
                        return;

                    $xti = new xt_orders_invoices();
                    $xti->url_data ['id'] = $id;
                    return $xti->getInvoicePdf();
                }
            }
        }

    }
}

?>