<?php
require_once 'Komfortkasse_Config.php';
require_once 'Komfortkasse_Order.php';

/**
 * Komfortkasse
 * Main Class, multi-shop
 */
class Komfortkasse
{
    const PLUGIN_VER = '1.11.1';
    const MAXLEN_SSL = 117;

    /**
     * Read orders.
     *
     * @return void
     */
    public static function readorders()
    {
        return Komfortkasse::read(false);
    }

    // end readorders()

    /**
     * Read refunds.
     *
     * @return void
     */
    public static function readrefunds()
    {
        return Komfortkasse::read(true);
    }

    // end readrefunds()

    /**
     * Read orders/refunds.
     *
     * @param bool $refunds if refunds should be read.
     *
     * @return void
     */
    public static function read($refunds)
    {
        if (!Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_export)) {
            return;
        }

        if (Komfortkasse::check() === false) {
            return;
        }

        // Schritt 1: alle IDs ausgeben.
        $param = Komfortkasse_Config::getRequestParameter('o');
        $param = Komfortkasse::kkdecrypt($param);

        if ($param === 'all') {
            $o = '';
            if ($refunds === true) {
                $ids = Komfortkasse_Order::getRefundIDs();
            } else {
                $ids = Komfortkasse_Order::getOpenIDs();
            }

            foreach ($ids as $id) {
                $o = $o . Komfortkasse::kk_csv($id);
            }

            return Komfortkasse_Config::output(Komfortkasse::kkencrypt($o));
        } else {
            $o = '';
            $ex = explode(';', $param);
            foreach ($ex as $id) {
                $id = trim($id);
                // Schritt 2: details pro auftrag ausgeben.
                if ($refunds === true) {
                    $order = Komfortkasse_Order::getRefund($id);
                } else {
                    $order = Komfortkasse_Order::getOrder($id);
                    if ($order && !empty($order ['payment_method']))
                        $order ['type'] = self::getOrderType($order);
                }

                if (!$order || !Komfortkasse::isRequestedShop($order)) {
                    continue;
                }

                $o = $o . http_build_query($order);
                $o = $o . "\n";
            }

            $cry = Komfortkasse::kkencrypt($o);
            if ($cry === false) {
                return Komfortkasse_Config::output(Komfortkasse::kkcrypterror());
            } else {
                return Komfortkasse_Config::output($cry);
            }
        }
        // end if
    }

    // end read()

    /**
     * Test.
     *
     * @return void
     */
    public static function test()
    {
        if (Komfortkasse::check() === false) {
            return;
        }

        $dec =Komfortkasse::kkdecrypt(Komfortkasse_Config::getRequestParameter('test'));

        $enc = Komfortkasse::kkencrypt($dec);

        return Komfortkasse_Config::output($enc);
    }

    // end test()

    /**
     * Init.
     *
     * Connects shops with Komfortkasse. New connection data is accepted only with a valid one-time pairing
     * token, which an admin creates in the plugin settings of a shop (button "Mit Komfortkasse verbinden").
     * Without a token, only the access code already stored for the shops of the request is accepted.
     * Each shop of a multistore installation has a connection of its own: with a token, init sets the
     * connection data of the shops given in parameter s, without s of the shop the token was created for;
     * other shops keep theirs. Error messages contain neither stored nor given values.
     *
     * @return void
     */
    public static function init()
    {
        $ret = '';

        $ret .= 'connection:connectionsuccess|';

        $ret .= 'accesskey:';

        $hashed = call_user_func('md5', Komfortkasse_Config::getRequestParameter('accesscode'));
        $accesscodeHash = Komfortkasse_Config::getRequestParameter('accesscode_hash');
        $apikey = Komfortkasse_Config::getRequestParameter('apikey');
        $token = Komfortkasse_Config::getRequestParameter('pairingtoken');

        $stored = Komfortkasse_Config::getStoredValues(Komfortkasse_Config::accesscode);
        $requested = Komfortkasse::getRequestedShops(array_keys($stored));

        // All checks come before anything is stored.
        $tokenShop = null;
        if ($token !== '') {
            $tokenShop = Komfortkasse_Config::getPairingTokenShop($token);
            // the shops of the request, without parameter s the shop the token was created for
            $shops = $requested !== null ? $requested : ($tokenShop !== null ? array ($tokenShop
            ) : array ());
            // the token must belong to one of these shops (and the shop must still exist)
            $error = ($tokenShop === null || !in_array($tokenShop, $shops, true) || !array_key_exists($tokenShop, $stored)) ? 'Pairing token invalid or expired!' : null;
        } else {
            // the shops of the request, without parameter s all shops (as before)
            $shops = $requested !== null ? $requested : array_keys($stored);
            $error = Komfortkasse::checkInitWithoutToken($hashed, $stored, $shops);
        }
        if ($error === null && !Komfortkasse_Config::hashEquals($hashed, $accesscodeHash)) {
            $error = 'MD5 Hashes do not match!';
        }
        if ($error === null && $token === '' && Komfortkasse::isOtherApiKeySet($apikey, $shops)) {
            // same format as before: the access code was checked
            return Komfortkasse_Config::output($ret . 'accesskeysuccess|apikey:API Key already set!');
        }
        if ($error === null && $token !== '' && !Komfortkasse_Config::consumePairingToken($token, $tokenShop)) {
            // used by another request in the meantime
            $error = 'Pairing token invalid or expired!';
        }
        if ($error !== null) {
            return Komfortkasse_Config::output($ret . $error);
        }

        // Set access code.
        Komfortkasse::setConnectionValue(Komfortkasse_Config::accesscode, $hashed, $shops);
        $ret .= ('accesskeysuccess|');
        if ($token !== '') {
            // proves to Komfortkasse that the token has been checked (older versions ignore it)
            $ret .= ('pairingtoken:pairingtokensuccess|');
        }

        $ret .= ('apikey:');
        // Set API key.
        Komfortkasse::setConnectionValue(Komfortkasse_Config::apikey, $apikey, $shops);

        $ret .= ('apikeysuccess|');

        $ret .= ('encryption:');
        $encryptionstring = null;
        // the tests below use the values just stored for the first of the shops
        $store = array ('store_id' => $shops [0]
        );
        // Look for openssl encryption.

        if (extension_loaded('openssl') === true) {

            // Look for public&privatekey encryption.
            $kpriv = Komfortkasse_Config::getRequestParameter('privateKey');
            $kpub = Komfortkasse_Config::getRequestParameter('publicKey');
            Komfortkasse::setConnectionValue(Komfortkasse_Config::privatekey, $kpriv, $shops);
            Komfortkasse::setConnectionValue(Komfortkasse_Config::publickey, $kpub, $shops);

            // Try with rsa.
            $crypttest = Komfortkasse_Config::getRequestParameter('testSSLEnc');
            $decrypt = Komfortkasse::kkdecrypt($crypttest, 'openssl', $kpriv);
            if ($decrypt === 'Can you hear me?') {
                $encryptionstring = 'openssl#' . OPENSSL_VERSION_TEXT . '#' . OPENSSL_VERSION_NUMBER . '|';
                Komfortkasse::setConnectionValue(Komfortkasse_Config::encryption, 'openssl', $shops);
            }
        }

        // Fallback: base64.
        if (!$encryptionstring) {
            // Try with base64 encoding.
            $crypttest = Komfortkasse_Config::getRequestParameter('testBase64Enc');
            $decrypt = Komfortkasse::kkdecrypt($crypttest, 'base64');
            if ($decrypt === 'Can you hear me?') {
                $encryptionstring = 'base64|';
                Komfortkasse::setConnectionValue(Komfortkasse_Config::encryption, 'base64', $shops);
            }
        }

        if (!$encryptionstring) {
            $encryptionstring = 'ERROR:no encryption possible|';
        }

        $ret .= ($encryptionstring);

        $encryption = Komfortkasse_Config::getConfig(Komfortkasse_Config::encryption, $store);
        $ret .= ('decryptiontest:');
        $decrypt = Komfortkasse::kkdecrypt($crypttest, $encryption,
                Komfortkasse_Config::getConfig(Komfortkasse_Config::privatekey, $store));
        if ($decrypt === 'Can you hear me?') {
            $ret .= ('ok');
        } else {
            $ret .= (Komfortkasse::kkcrypterror($encryption));
        }

        $ret .= ('|encryptiontest:');
        $encrypt = Komfortkasse::kkencrypt('Yes, I see you!', $encryption,
                Komfortkasse_Config::getConfig(Komfortkasse_Config::publickey, $store));
        if ($encrypt !== false) {
            $ret .= ($encrypt);
        } else {
            $ret .= (Komfortkasse::kkcrypterror($encryption));
        }

        return Komfortkasse_Config::output($ret);
    }

    // end init()

    /**
     * Shops given in parameter s that exist in this installation.
     *
     * @param array $known IDs of the shops that have the plugin settings
     *
     * @return array|null shop IDs, null if parameter s is not given
     */
    private static function getRequestedShops($known)
    {
        $shops = Komfortkasse::getRequestedShopIds();
        if ($shops === null)
            return null;
        return array_values(array_intersect($shops, $known));
    }

    /**
     * Check an init call without pairing token: only the access code already stored for each of the
     * shops is accepted, so no shop gets connected and no other code is replaced without the shop admin.
     *
     * @param string $hashed hashed access code from the request
     * @param array $stored stored access codes, shop ID => value
     * @param array $shops shops of the request
     *
     * @return string|null error message, null if accepted
     */
    private static function checkInitWithoutToken($hashed, $stored, $shops)
    {
        foreach ($shops as $shop) {
            if (Komfortkasse_Config::hasValue($stored [$shop]) && !Komfortkasse_Config::hashEquals($stored [$shop], $hashed))
                return 'Access Code already set!';
        }
        foreach ($shops as $shop) {
            if (!Komfortkasse_Config::hasValue($stored [$shop]))
                return 'Pairing token missing!';
        }
        if (count($shops) === 0)
            return 'Pairing token missing!';
        return null;
    }

    /**
     * Is a different API key set for one of the shops (without token, it is not replaced)?
     *
     * @param string $apikey API key from the request
     * @param array $shops shops of the request
     *
     * @return bool
     */
    private static function isOtherApiKeySet($apikey, $shops)
    {
        $stored = Komfortkasse_Config::getStoredValues(Komfortkasse_Config::apikey);
        foreach ($shops as $shop) {
            if (isset($stored [$shop]) && Komfortkasse_Config::hasValue($stored [$shop]) && $stored [$shop] !== $apikey)
                return true;
        }
        return false;
    }

    /**
     * Store a connection value for the shops.
     *
     * @param string $key
     * @param string $value
     * @param array $shops
     *
     * @return void
     */
    private static function setConnectionValue($key, $value, $shops)
    {
        foreach ($shops as $shop)
            Komfortkasse_Config::setConfig($key, $value, array ('store_id' => $shop
            ));
    }

    /**
     * Update orders.
     *
     * @return void
     */
    public static function updateorders()
    {
        return Komfortkasse::update(false);
    }

    // end updateorders()

    /**
     * Update refunds.
     *
     * @return void
     */
    public static function updaterefunds()
    {
        return Komfortkasse::update(true);
    }

    // end updaterefunds()

    /**
     * Update refunds or order.
     *
     * @param bool $refunds if refunds should be updated.
     *
     * @return void
     */
    public static function update($refunds)
    {
        if (!Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_update)) {
            return;
        }

        if (Komfortkasse::check() === false) {
            return;
        }

        $param = Komfortkasse_Config::getRequestParameter('o');
        $param = Komfortkasse::kkdecrypt($param);

        if ($refunds === false) {
            $openids = Komfortkasse_Order::getOpenIDs();
        }

        $o = '';
        $lines = explode("\n", $param);

        foreach ($lines as $line) {
            $col = explode(';', $line);

            $count = Komfortkasse::mycount($col);
            $id = trim($col [0]);
            if ($count > 1) {
                $status = trim($col [1]);
            } else {
                $status = null;
            }

            if ($count > 2) {
                $callbackid = trim($col [2]);
            } else {
                $callbackid = null;
            }

            if (empty($id) === true || empty($status) === true) {
                continue;
            }

            if ($refunds === true) {
                Komfortkasse_Order::updateRefund($id, $status, $callbackid);
            } else {

                $order = Komfortkasse_Order::getOrder($id);
                if (!$order || $id != $order ['number'] || !Komfortkasse::isRequestedShop($order)) {
                    continue;
                }
                if (!Komfortkasse_Config::isActive(Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_update, $order))) {
                    continue;
                }

                $newstatus = Komfortkasse::getNewStatus($status, $order);
                if (empty($newstatus) === true) {
                    if ($status == 'PAID' && method_exists('Komfortkasse_Order', 'setPaid')) {
                        Komfortkasse_Order::setPaid($order, $callbackid);
                        $o = $o . Komfortkasse::kk_csv($id);
                    }
                    continue;
                }

                // only update if order status update is necessary (dont update if order has been updated manually)
                if ($order ['status'] == $newstatus) {
                    $o = $o . Komfortkasse::kk_csv($id);
                    continue;
                }

                // dont update if order is no longer relevant (will be marked as DISAPPEARED later on)
                $updateOk = in_array($order ['number'], $openids);
                if ($updateOk === false) {
                    // setting from CANCELLED to PAID is allowed if not open
                    if ($status == 'PAID' && $order ['status'] == Komfortkasse::getNewStatus('CANCELLED', $order))
                        $updateOk = true;
                }
                if ($updateOk === false)
                    continue;

                Komfortkasse_Order::updateOrder($order, $newstatus, $callbackid);
            }

            $o = $o . Komfortkasse::kk_csv($id);
        } // end foreach

        $cry = Komfortkasse::kkencrypt($o);
        if ($cry === false) {
            return Komfortkasse_Config::output(Komfortkasse::kkcrypterror());
        } else {
            return Komfortkasse_Config::output($cry);
        }
    }

    // end update()
    private static function isOpen($order)
    {
        $status = '';
        switch ($order ['type']) {
            case 'PREPAYMENT':
                $status = Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open, $order);
                break;
            case 'INVOICE':
                $status = Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_invoice, $order);
                break;
            case 'COD':
                $status = Komfortkasse_Config::getConfig(Komfortkasse_Config::status_open_cod, $order);
                break;
            default:
                return false;
        }

        return in_array($order ['status'], explode(',', trim(str_replace('"', '', $status))));
    }

    /**
     * Notify order.
     *
     * @param unknown $id Order ID
     *
     * @return void
     */
    public static function notifyorder($id)
    {
        Komfortkasse_Config::log('notifyorder BEGIN ' . $id);
        if (!Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_export)) {
            Komfortkasse_Config::log('notifyorder END: global config not active');
            return;
        }

        $order = Komfortkasse_Order::getOrder($id);
        if (!$order) {
            Komfortkasse_Config::log('notifyorder END: order not found');
            return;
        }
        $order ['type'] = self::getOrderType($order);
        if (!$order ['type'])
            return;
        if (!Komfortkasse_Config::isActive(Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_export, $order))) {
            Komfortkasse_Config::log('notifyorder END: order config not active');
            return;
        }
        // See if order is relevant.
        if (!self::isOpen($order)) {
            Komfortkasse_Config::log('notifyorder END: order not open (1)');
            return;
        }
        if (method_exists('Komfortkasse_Order', 'isOpen') && !Komfortkasse_Order::isOpen($order)) {
            Komfortkasse_Config::log('notifyorder END: order not open (2)');
            return;
        }

        $ret = Komfortkasse::notifyorderInternal($order, 'neworder');
        Komfortkasse_Config::log('notifyorder END: ' . $ret);
    }

    private static function notifyorderInternal($order, $path)
    {
        $queryRaw = http_build_query($order);
        $queryEnc = Komfortkasse::kkencrypt($queryRaw);
        if ($queryEnc === false || $queryEnc === null || $queryEnc === '') {
            // never send the key and the code hash without data
            return 'encryption failed';
        }
        $query = http_build_query(
                array ('q' => $queryEnc,
                        'hash' => Komfortkasse_Config::getConfig(Komfortkasse_Config::accesscode, $order),
                        'key' => Komfortkasse_Config::getConfig(Komfortkasse_Config::apikey, $order)
                ));
        // API key and access code hash are sent with the request, so only ever use TLS
        // and never fall back to plain HTTP. If the push fails, Komfortkasse still picks
        // the order up on its regular sync.
        $url = 'https://ssl.komfortkasse.eu/api/shop/' . $path . '.jsf';
        $timeout = 2;
        $result = false;
        $curlError = null;

        if (extension_loaded('curl')) {

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            // No redirects: a 307/308 would resend the POST body (incl. key) elsewhere.
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_NOSIGNAL, 1);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $query);
            $result = @curl_exec($ch);
            if ($result === false) {
                $curlError = 'curl: ' . curl_error($ch);
                // On timeout don't retry, so order creation isn't delayed twice.
                if (curl_errno($ch) == 28)
                    $result = $curlError;
            }
            @curl_close($ch);
        }

        if ($result === false && !in_array('https', stream_get_wrappers())) {

            // No openssl extension: skip rather than send the key unencrypted.
            $result = ($curlError ? $curlError . '; ' : '') . 'https stream wrapper not available';
        } else if ($result === false) {

            // No curl, or curl failed (e.g. missing CA bundle for curl): try PHP streams,
            // which use OpenSSL's / the system's CA store. Still TLS with peer verification.
            $contextData = array ('method' => 'POST','timeout' => $timeout,'follow_location' => 0,
                    'header' => "Connection: close\r\nContent-Type: application/x-www-form-urlencoded\r\n" . 'Content-Length: ' . strlen($query) . "\r\n",
                    'content' => $query
            );

            $sslData = array ('verify_peer' => true,'verify_peer_name' => true,'peer_name' => 'ssl.komfortkasse.eu'
            );

            $context = stream_context_create(array ('http' => $contextData,'ssl' => $sslData
            ));

            $result = @file_get_contents($url, false, $context);
            if ($result === false) {
                $e = error_get_last();
                $result = ($curlError ? $curlError . '; ' : '') . 'stream: ' . ($e ? $e ['message'] : 'request failed');
            }
        }

        return $result;
    }

    // end notifyorder()

    /**
     * Info.
     *
     * @return void
     */
    public static function info()
    {
        if (Komfortkasse::check() === false) {
            return;
        }

        $version = Komfortkasse_Config::getVersion();

        $o = '';
        $o = $o . Komfortkasse::kk_csv($version);
        $o = $o . Komfortkasse::kk_csv(Komfortkasse::PLUGIN_VER);

        $cry = Komfortkasse::kkencrypt($o);
        if ($cry === false) {
            return Komfortkasse_Config::output(Komfortkasse::kkcrypterror());
        } else {
            return Komfortkasse_Config::output($cry);
        }
    }

    // end info()

    /**
     * Retrieve new status.
     *
     * @param unknown $status Status
     *
     * @return mixed
     */
    protected static function getNewStatus($status, $order)
    {
        $orderType = self::getOrderType($order);

        switch ($orderType) {
            case 'PREPAYMENT':
                switch ($status) {
                    case 'PAID':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_paid, $order);
                    case 'CANCELLED':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_cancelled, $order);
                }
                return null;
            case 'INVOICE':
                switch ($status) {
                    case 'PAID':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_paid_invoice, $order);
                    case 'CANCELLED':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_cancelled_invoice, $order);
                }
                return null;
            case 'COD':
                switch ($status) {
                    case 'PAID':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_paid_cod, $order);
                    case 'CANCELLED':
                        return Komfortkasse_Config::getConfig(Komfortkasse_Config::status_cancelled_cod, $order);
                }
                return null;
        }
    }

    // end getNewStatus()

    /**
     * Check.
     *
     * @return boolean
     */
    public static function check()
    {
        $ac = Komfortkasse_Config::getRequestParameter('accesscode');
        if (!is_string($ac) || $ac === '')
            return false;
        $md5 = call_user_func('md5', $ac);

        $shops = Komfortkasse::getRequestedShopIds();
        if ($shops !== null) {
            // every shop of the request must have this access code (orders are read from all of them)
            if (count($shops) === 0)
                return false;
            foreach ($shops as $shop) {
                if (!self::hashEquals((string) Komfortkasse_Config::getConfig(Komfortkasse_Config::accesscode, array ('store_id' => $shop
                )), $md5))
                    return false;
            }
            return true;
        } else {
            return self::hashEquals((string) Komfortkasse_Config::getConfig(Komfortkasse_Config::accesscode), $md5);
        }
    }

    // constant-time comparison
    private static function hashEquals($known, $given)
    {
        return Komfortkasse_Config::hashEquals($known, $given);
    }

    // end check()

    /**
     * Encrypt.
     *
     * @param string $s String to encrypt
     * @param string $encryption encryption method
     * @param string $keystring key string
     *
     * @return mixed
     *
     */
    protected static function kkencrypt($s, $encryption = null, $keystring = null)
    {
        if (!$encryption) {
            $encryption = Komfortkasse_Config::getConfig(Komfortkasse_Config::encryption,
                    Komfortkasse::getStoreIdOrderFromRequest());
        }
        if (!$keystring) {
            $keystring = Komfortkasse_Config::getConfig(Komfortkasse_Config::publickey,
                    Komfortkasse::getStoreIdOrderFromRequest());
        }
        if ($s === '') {
            return '';
        }

        switch ($encryption) {
            case 'openssl':
                return Komfortkasse::kkencrypt_openssl($s, $keystring);
            case 'base64':
                return Komfortkasse::kkencrypt_base64($s);
        }
    }

    // end kkencrypt()

    /**
     * Decrypt.
     *
     *
     * @param string $s String to decrypt
     * @param string $encryption encryption method
     * @param string $keystring key string
     *
     * @return Ambigous <boolean, string>|string
     */
    public static function kkdecrypt($s, $encryption = null, $keystring = null)
    {
        if (!$encryption) {
            $encryption = Komfortkasse_Config::getConfig(Komfortkasse_Config::encryption,
                    Komfortkasse::getStoreIdOrderFromRequest());
        }
        if (!$keystring) {
            $keystring = Komfortkasse_Config::getConfig(Komfortkasse_Config::privatekey,
                    Komfortkasse::getStoreIdOrderFromRequest());
        }
        if ($s === '') {
            return '';
        }

        switch ($encryption) {
            case 'openssl':
                return Komfortkasse::kkdecrypt_openssl($s, $keystring);
            case 'base64':
                return Komfortkasse::kkdecrypt_base64($s);
        }
    }

    // end kkdecrypt()

    /**
     * Show encryption/decryption error.
     *
     * @param string $encryption encryption method
     *
     * @return mixed
     */
    protected static function kkcrypterror($encryption = null)
    {
        if (!$encryption) {
            $encryption = Komfortkasse_Config::getConfig(Komfortkasse_Config::encryption,
                    Komfortkasse::getStoreIdOrderFromRequest());
        }

        switch ($encryption) {
            case 'openssl':
                return str_replace(':', ';', openssl_error_string());
        }
    }

    // end kkcrypterror()

    /**
     * Encrypt with base 64.
     *
     * @param string $s String to encrypt
     *
     * @return string decrypted string
     */
    protected static function kkencrypt_base64($s)
    {
        return Komfortkasse::mybase64_encode($s);
    }

    // end kkencrypt_base64()

    /**
     * Decrypt with base 64.
     *
     * @param string $s String to decrypt
     *
     * @return string decrypted string
     */
    protected static function kkdecrypt_base64($s)
    {
        return Komfortkasse::mybase64_decode($s);
    }

    // end kkdecrypt_base64()

    /**
     * Encrypt with open ssl.
     *
     * @param string $s String to encrypt
     * @param string $keystring Key string
     *
     * @return string decrypted string
     */
    protected static function kkencrypt_openssl($s, $keystring)
    {
        $ret = '';

        $pubkey = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($keystring, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_get_publickey($pubkey);
        if ($key === false) {
            return false;
        }

        do {
            $current = substr($s, 0, Komfortkasse::MAXLEN_SSL);
            $s = substr($s, Komfortkasse::MAXLEN_SSL);
            if (openssl_public_encrypt($current, $encrypted, $key) === false) {
                return false;
            }

            $ret = $ret . "\n" . Komfortkasse::mybase64_encode($encrypted);
        } while ( $s );

        if (PHP_VERSION_ID < 80000)
            openssl_free_key($key);
        return $ret;
    }

    // end kkencrypt_openssl()

    /**
     * Decrypt with open ssl.
     *
     * @param string $s String to decrypt
     * @param string $keystring Key string
     *
     * @return string decrypted string
     */
    protected static function kkdecrypt_openssl($s, $keystring)
    {
        $ret = '';

        $privkey = "-----BEGIN RSA PRIVATE KEY-----\n" . chunk_split($keystring, 64, "\n") . "-----END RSA PRIVATE KEY-----\n";
        $key = openssl_get_privatekey($privkey);
        if ($key === false) {
            return false;
        }

        $parts = explode("\n", $s);
        foreach ($parts as $part) {
            $part = str_replace("\r", '', $part);
            if ($part) {
                if (openssl_private_decrypt(Komfortkasse::mybase64_decode($part), $decrypted, $key) === false) {
                    return false;
                }
                $ret = $ret . $decrypted;
            }
        }

        if (PHP_VERSION_ID < 80000)
            openssl_free_key($key);
        return $ret;
    }

    // end kkdecrypt_openssl()

    /**
     * Output CSV.
     *
     * @param string $s String to output
     *
     * @return string CSV
     */
    protected static function kk_csv($s)
    {
        // ISO-8859-1 -> UTF-8 as utf8_encode() did (deprecated since PHP 8.2), same output
        $s = function_exists('mb_convert_encoding') ? mb_convert_encoding((string) $s, 'UTF-8', 'ISO-8859-1') : utf8_encode((string) $s);
        return '"' . str_replace('"', '', str_replace(';', ',', $s)) . '";';
    }

    // end kk_csv()

    /**
     * Count
     *
     * @param array $array Arrays
     *
     * @return int count
     */
    protected static function mycount($array)
    {
        return count($array);
    }

    // end mycount()
    protected static function mybase64_decode($s)
    {
        return base64_decode($s);
    }

    // end mybase64_decode()
    protected static function mybase64_encode($s)
    {
        return base64_encode($s);
    }

    // end mybase64_encode()
    public static function getOrderType($order)
    {
        $payment_method = $order ['payment_method'];
        $paycodes = preg_split('/,/',
                trim(str_replace('"', '', Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods, $order))));
        if (in_array($payment_method, $paycodes))
            return 'PREPAYMENT';
        $paycodes = preg_split('/,/',
                trim(
                        str_replace('"', '',
                                Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_invoice, $order))));
        if (in_array($payment_method, $paycodes))
            return 'INVOICE';
        $paycodes = preg_split('/,/',
                trim(
                        str_replace('"', '',
                                Komfortkasse_Config::getConfig(Komfortkasse_Config::payment_methods_cod, $order))));
        if (in_array($payment_method, $paycodes))
            return 'COD';
        return '';
    }

    public static function readinvoicepdf()
    {
        Komfortkasse_Order::getInvoicePdfPrepare();

        if (!Komfortkasse_Config::getConfig(Komfortkasse_Config::activate_export)) {
            return;
        }

        if (Komfortkasse::check() === false) {
            return;
        }

        $invoiceNumber = Komfortkasse_Config::getRequestParameter('o');
        $invoiceNumber = Komfortkasse::kkdecrypt($invoiceNumber);
        $orderNumber = Komfortkasse_Config::getRequestParameter('order_id');
        $orderNumber = Komfortkasse::kkdecrypt($orderNumber);
        $order = Komfortkasse_Order::getOrder($orderNumber);
        if (!$order || !Komfortkasse::isRequestedShop($order))
            return;

        return Komfortkasse_Order::getInvoicePdf($invoiceNumber, $orderNumber);
    }

    public static function readconfig()
    {
        $key = Komfortkasse_Config::getRequestParameter('confkey');

        // Only the plugin's own non-secret settings may be read (no authentication on this
        // action). getConfig() resolves any PHP constant, so a blacklist would expose e.g.
        // other constants of the shop configuration.
        $allowed = array (Komfortkasse_Config::activate_export,Komfortkasse_Config::activate_update,
                Komfortkasse_Config::payment_methods,Komfortkasse_Config::status_open,Komfortkasse_Config::status_paid,
                Komfortkasse_Config::status_cancelled,Komfortkasse_Config::payment_methods_invoice,
                Komfortkasse_Config::status_open_invoice,Komfortkasse_Config::status_paid_invoice,
                Komfortkasse_Config::status_cancelled_invoice,Komfortkasse_Config::payment_methods_cod,
                Komfortkasse_Config::status_open_cod,Komfortkasse_Config::status_paid_cod,
                Komfortkasse_Config::status_cancelled_cod,Komfortkasse_Config::encryption
        );
        if (!in_array($key, $allowed, true))
            return null;

        $storeid = Komfortkasse_Config::getRequestParameter('storeid');

        $order = null;
        if (preg_match('/^[0-9]+$/', $storeid))
            $order = array ('store_id' => (int) $storeid
            );

        Komfortkasse_Config::output(Komfortkasse_Config::getConfig($key, $order));
    }

    public static function apitest()
    {
        // The test notification sends API key and access code hash to Komfortkasse and returns its answer,
        // which on errors may contain them: only for the access code (the server always sends it).
        if (Komfortkasse::check() === false) {
            return;
        }

        $order = Komfortkasse::getStoreIdOrderFromRequest();
        $order['order_id'] = 'apitest';
        $ret = Komfortkasse::notifyorderInternal($order, 'test');
        Komfortkasse_Config::output($ret);
    }

    private static function getStoreIdOrderFromRequest()
    {
        $shops = Komfortkasse::getRequestedShopIds();
        if (!$shops)
            return null;
        return array ('store_id' => $shops [0]
        );
    }

    /**
     * Shop IDs of parameter s (as entered in Komfortkasse).
     *
     * @return array|null IDs, null if parameter s is not given
     */
    private static function getRequestedShopIds()
    {
        $subshops = str_replace(' ', '', Komfortkasse_Config::getRequestParameter('s'));
        if ($subshops === '')
            return null;
        $shops = array ();
        foreach (explode(',', $subshops) as $subshop) {
            if (preg_match('/^[0-9]+$/', $subshop) && !in_array((int) $subshop, $shops, true))
                $shops [] = (int) $subshop;
        }
        return $shops;
    }

    // Does the order belong to one of the shops of parameter s (without s: to any shop)?
    private static function isRequestedShop($order)
    {
        $shops = Komfortkasse::getRequestedShopIds();
        return $shops === null || in_array((int) $order ['store_id'], $shops, true);
    }
}