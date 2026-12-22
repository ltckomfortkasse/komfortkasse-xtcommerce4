<?php

/**
 * Komfortkasse
 * Config Class
 *
 * @version 1.11.1-xtc4/5/6
 */
class Komfortkasse_Config
{
    const activate_export = 'KOMFORTKASSE_ACTIVATE_EXPORT';
    const activate_update = 'KOMFORTKASSE_ACTIVATE_UPDATE';
    const payment_methods = 'KOMFORTKASSE_PAYMENT_CODES';
    const status_open = 'KOMFORTKASSE_STATUS_OPEN';
    const status_paid = 'KOMFORTKASSE_STATUS_PAID';
    const status_cancelled = 'KOMFORTKASSE_STATUS_CANCELLED';
    const payment_methods_invoice = 'KOMFORTKASSE_PAYMENT_CODES_INVOICE';
    const status_open_invoice = 'KOMFORTKASSE_STATUS_OPEN_INVOICE';
    const status_paid_invoice = 'KOMFORTKASSE_STATUS_PAID_INVOICE';
    const status_cancelled_invoice = 'KOMFORTKASSE_STATUS_CANCELLED_INVOICE';
    const payment_methods_cod = 'KOMFORTKASSE_PAYMENT_CODES_COD';
    const status_open_cod = 'KOMFORTKASSE_STATUS_OPEN_COD';
    const status_paid_cod = 'KOMFORTKASSE_STATUS_PAID_COD';
    const status_cancelled_cod = 'KOMFORTKASSE_STATUS_CANCELLED_COD';
    const encryption = 'KOMFORTKASSE_ENCRYPTION';
    const accesscode = 'KOMFORTKASSE_ACCESSCODE';
    const apikey = 'KOMFORTKASSE_APIKEY';
    const publickey = 'KOMFORTKASSE_PUBLICKEY';
    const privatekey = 'KOMFORTKASSE_PRIVATEKEY';

    // One-time pairing tokens, at most one per shop: only the SHA-256 hash and the expiry time are
    // stored, in a table of their own (not in the plugin settings, not in readconfig).
    const PAIRINGTOKEN_LIFETIME = 3600;
    const CONNECT_URL = 'https://ssl.komfortkasse.eu/public/shop-connect';

    // changing constants at runtime is necessary for init, therefore save them in cache
    private static $cache = array ();


    /**
     * The connection fields that init sets. They are only shown in the plugin settings, saving the
     * settings never changes them (hook class.plugin.php:setPluginConfigTop).
     *
     * @return array
     */
    public static function getConnectionKeys()
    {
        return array (self::encryption,self::accesscode,self::apikey,self::publickey,self::privatekey
        );

    }


    /**
     * Is this a real value? The installer sets 'undefined'.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function hasValue($value)
    {
        return $value !== null && $value !== false && $value !== '' && $value !== 'undefined';

    }


    /**
     * Values of a setting as stored in the database, per shop, past the constants of this request.
     *
     * @param string $constant_key
     *
     * @return array shop ID => value (all shops that have the setting)
     */
    public static function getStoredValues($constant_key)
    {
        global $db;
        $values = array ();
        $rs = $db->Execute("select shop_id, config_value from " . TABLE_PLUGIN_CONFIGURATION . " where config_key=?", array ($constant_key
        ));
        while ( $rs && !$rs->EOF ) {
            $values [(int) $rs->fields ['shop_id']] = $rs->fields ['config_value'];
            $rs->MoveNext();
        }
        return $values;

    }


    public static function hashEquals($known, $given)
    {
        $known = (string) $known;
        $given = (string) $given;
        if (function_exists('hash_equals'))
            return hash_equals($known, $given);
        if (strlen($known) !== strlen($given))
            return false;
        $diff = 0;
        for($i = 0; $i < strlen($known); $i++)
            $diff |= ord($known [$i]) ^ ord($given [$i]);
        return $diff === 0;

    }


    private static function getPairingTable()
    {
        return DB_PREFIX . '_komfortkasse_pairing';

    }


    /**
     * Create the table for the pairing tokens before the first token (installation and update create it too,
     * see installer/ltc_komfortkasse.xml).
     *
     * @return void
     */
    public static function createPairingTable()
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::getPairingTable() . " (shop_id INT NOT NULL, token_hash CHAR(64) NOT NULL, expires INT NOT NULL, PRIMARY KEY (shop_id)) DEFAULT CHARSET=utf8");

    }


    /**
     * Create a new one-time pairing token for a shop. It replaces an older token of this shop.
     *
     * @param int $store_id
     *
     * @return string the token; only its hash is stored
     */
    public static function createPairingToken($store_id)
    {
        if (function_exists('random_bytes')) {
            $bytes = random_bytes(32);
        } else {
            $strong = false;
            $bytes = function_exists('openssl_random_pseudo_bytes') ? openssl_random_pseudo_bytes(32, $strong) : false;
            if ($bytes === false || !$strong)
                throw new Exception('No secure random number generator available');
        }
        $token = bin2hex($bytes);

        global $db;
        self::createPairingTable();
        $db->Execute("replace into " . self::getPairingTable() . " (shop_id, token_hash, expires) values (?, ?, ?)", array ((int) $store_id,hash('sha256', $token),time() + self::PAIRINGTOKEN_LIFETIME
        ));
        return $token;

    }


    /**
     * The shop a pairing token was created for, without using it up.
     *
     * @param string $token
     *
     * @return int|null shop ID, null if the token is not valid (unknown, expired or already used)
     */
    public static function getPairingTokenShop($token)
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token))
            return null;
        $hash = hash('sha256', $token);
        $rs = self::queryPairingTable("select shop_id, token_hash, expires from " . self::getPairingTable() . " where token_hash=?", array ($hash
        ));
        if (!$rs || $rs->EOF)
            return null;
        if ((int) $rs->fields ['expires'] <= time() || !self::hashEquals($rs->fields ['token_hash'], $hash))
            return null;
        return (int) $rs->fields ['shop_id'];

    }


    /**
     * Use up a pairing token. Only one request can succeed, even if several arrive at the same time.
     *
     * @param string $token
     * @param int $store_id shop the token was created for
     *
     * @return bool
     */
    public static function consumePairingToken($token, $store_id)
    {
        if (self::getPairingTokenShop($token) !== (int) $store_id)
            return false;
        global $db;
        $rs = self::queryPairingTable("delete from " . self::getPairingTable() . " where shop_id=? and token_hash=? and expires>?", array ((int) $store_id,hash('sha256', $token),time()
        ));
        return $rs !== false && $db->Affected_Rows() >= 1;

    }


    /**
     * A query on the pairing table, without an SQL error if the table is missing.
     *
     * @return mixed record set, false on error
     */
    private static function queryPairingTable($sql, $params)
    {
        global $db;
        // xt:Commerce stops the request on SQL errors
        if (!$db->GetOne("select count(*) from information_schema.tables where table_schema=database() and table_name=?", array (self::getPairingTable()
        )))
            return false;
        return $db->Execute($sql, $params);

    }


    public static function setConfig($constant_key, $value, $order = null)
    {
        $store_id = $order ? (int) $order ['store_id'] : 0;


        global $db;
        $sql = "update " . TABLE_PLUGIN_CONFIGURATION . " set config_value=? where config_key=?";
        if ($order) {
            $sql .= " and shop_id=?";
            $db->execute($sql, array ($value,$constant_key,$store_id
            ));
        } else {
            $db->execute($sql, array ($value,$constant_key
            ));
        }

        $cache_key = $store_id . '_' . $constant_key;
        self::$cache [$cache_key] = $value;

    }


    public static function getConfig($constant_key, $order = null)
    {
        $store_id = null;
        if ($order != null) {
            $store_id = $order ['store_id'];
        } else {
            // export und update werden in den getId Methoden nochmals extra berücksichtigt.
            if ($constant_key == self::activate_export)
                return true;
            if ($constant_key == self::activate_update)
                return true;
        }
        $store_id = (int) $store_id;

        // The constants hold the settings of the shop of the request (domain). For an order or a shop of
        // parameter s, use the settings of that shop.
        $cache_key = $store_id . '_' . $constant_key;
        if (!array_key_exists($cache_key, self::$cache) && $store_id > 0)
            self::loadShopConfig($store_id);
        if (!array_key_exists($cache_key, self::$cache))
            self::$cache [$cache_key] = defined($constant_key) ? constant($constant_key) : '';

        return self::$cache [$cache_key];

    }


    // the plugin settings of one shop as stored in the database, into the cache
    private static function loadShopConfig($store_id)
    {
        global $db;
        $rs = $db->Execute("select config_key, config_value from " . TABLE_PLUGIN_CONFIGURATION . " where shop_id=? and config_key like 'KOMFORTKASSE\\_%'", array ((int) $store_id
        ));
        while ( $rs && !$rs->EOF ) {
            $cache_key = (int) $store_id . '_' . $rs->fields ['config_key'];
            if (!array_key_exists($cache_key, self::$cache))
                self::$cache [$cache_key] = $rs->fields ['config_value'];
            $rs->MoveNext();
        }

    }


    /**
     * Is a switch (Export/Update Bestellungen) on? The settings store the strings 'true' and 'false'.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isActive($value)
    {
        return $value !== null && $value !== false && $value !== '' && $value !== 'false' && $value !== '0' && $value !== 0;

    }


    public static function getRequestParameter($key)
    {
        // POST wins if set and non-empty (as before); missing keys and arrays give ''
        // instead of PHP 8 warnings / TypeErrors
        $value = !empty($_POST [$key]) ? $_POST [$key] : (isset($_GET [$key]) ? $_GET [$key] : '');
        if (!is_string($value))
            return '';
        return rawurldecode($value);

    }


    public static function getVersion()
    {
        if (_SYSTEM_VERSION)
            return _SYSTEM_VERSION;
        global $db;
        $rs = $db->execute("select config_value from " . TABLE_CONFIGURATION . " where config_key='_SYSTEM_VERSION'");
        if (!$rs->EOF) {
            $f = $rs->fields;
            return $f ['config_value'];
        }

    }


    public static function output($s)
    {
        // plain text, so request values in messages are never rendered as HTML
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo $s;

    }

    public static function log($s)
    {
        global $logHandler;
        if (is_object($logHandler) && method_exists($logHandler, '_addLog'))
            $logHandler->_addLog('success', 'ltc_komfortkasse', '', $s);
    }
}
?>