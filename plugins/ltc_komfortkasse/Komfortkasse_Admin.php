<?php
require_once dirname(__FILE__) . '/Komfortkasse_Config.php';
require_once dirname(__FILE__) . '/Komfortkasse.php';

/**
 * Komfortkasse
 * Admin: connecting a shop from the plugin settings (button "Mit Komfortkasse verbinden").
 *
 * The button creates a one-time pairing token for the shop and sends it to Komfortkasse with a form that
 * submits itself. The token proves that the connection was started in the shop admin. Each shop of a
 * multistore installation is connected on its own.
 *
 * @version 1.11.1-xtc4/5/6
 */
class Komfortkasse_Admin
{
    const PLUGIN_CODE = 'ltc_komfortkasse';

    // first setting of each shop: the connection section is shown above it
    const FIRST_FIELD = 'KOMFORTKASSE_ACTIVATE_EXPORT';

    private static $storedAccessCodes = null;


    /**
     * Hook class.plugin.php:setPluginConfigTop. Saving the plugin settings never changes the connection
     * fields: a settings page opened before connecting would otherwise write the old values back when it
     * is saved, and so end the new connection.
     *
     * @param array $data form data of the plugin settings (conf_<key>_shop_<id>)
     *
     * @return array form data with the stored connection values
     */
    public static function keepConnectionFields($data)
    {
        global $db;
        if (!is_array($data) || empty($data ['plugin_id']))
            return $data;
        $pluginId = (int) $data ['plugin_id'];
        if ($db->GetOne("select code from " . TABLE_PLUGIN_PRODUCTS . " where plugin_id=?", array ($pluginId
        )) !== self::PLUGIN_CODE)
            return $data;

        $keys = Komfortkasse_Config::getConnectionKeys();
        $rs = $db->Execute("select shop_id, config_key, config_value from " . TABLE_PLUGIN_CONFIGURATION . " where plugin_id=? and config_key in (" . implode(',', array_fill(0, count($keys), '?')) . ")", array_merge(array ($pluginId
        ), $keys));
        while ( $rs && !$rs->EOF ) {
            $data ['conf_' . $rs->fields ['config_key'] . '_shop_' . $rs->fields ['shop_id']] = $rs->fields ['config_value'];
            $rs->MoveNext();
        }
        return $data;

    }


    /**
     * Hook class.ExtEditForm.php:_switchFormField_top, for the fields of this plugin: the connection fields
     * are read-only, and the connection section of each shop is shown above its first setting.
     *
     * @param ExtEditForm $form
     * @param array $line_data field (may be changed)
     *
     * @return mixed component to show instead of the field, null for the field itself
     */
    public static function formField($form, &$line_data)
    {
        if (!preg_match('/^conf_([A-Z_]+)_shop_([0-9]+)$/', (string) $line_data ['name'], $m))
            return null;
        $key = $m [1];
        $shopId = (int) $m [2];

        if (in_array($key, Komfortkasse_Config::getConnectionKeys(), true)) {
            // set by Komfortkasse when connecting, only shown here (saving keeps the stored value)
            $line_data ['readonly'] = true;
            return null;
        }

        if ($key !== self::FIRST_FIELD || !empty($line_data ['kk_connect_shown']))
            return null;

        $field = $line_data;
        $field ['kk_connect_shown'] = true;

        $section = new PhpExt_Panel();
        $section->setBorder(false)->setHtml(self::getConnectSection($shopId));

        $panel = new PhpExt_Panel();
        $panel->setBorder(false)->setLayout(new PhpExt_Layout_FormLayout());
        $panel->addItem($section);
        $panel->addItem($form->_switchFormField($field));
        return $panel;

    }


    /**
     * HTML of the connection section of a shop: status, button, hints.
     *
     * @param int $shopId
     *
     * @return string
     */
    private static function getConnectSection($shopId)
    {
        global $xtc_acl, $store_handler;

        if (self::$storedAccessCodes === null)
            self::$storedAccessCodes = Komfortkasse_Config::getStoredValues(Komfortkasse_Config::accesscode);
        $connected = isset(self::$storedAccessCodes [$shopId]) && Komfortkasse_Config::hasValue(self::$storedAccessCodes [$shopId]);
        $mayConnect = is_object($xtc_acl) && $xtc_acl->checkPermission('plugin_installed', 'edit') && !empty($_SESSION ['admin_user'] ['admin_key']);

        $h = '<div class="komfortkasse-connect" id="komfortkasse_connect_' . $shopId . '" style="margin:0 0 15px 0;padding:10px 12px;border:1px solid #c8d4e0;background:#f5f8fb;line-height:1.5">';
        $h .= '<b>' . self::text('Verbindung zu Komfortkasse', 'Connection to Komfortkasse') . '</b><br>';
        $h .= self::text('Status', 'Status') . ': <b class="komfortkasse-connect-status">' . ($connected ? self::text('Verbunden', 'Connected') : self::text('Nicht verbunden', 'Not connected')) . '</b><br>';
        if ($mayConnect) {
            $url = _SRV_WEB . 'adminHandler.php?load_section=ltc_komfortkasse_connect&plugin=' . self::PLUGIN_CODE . '&pg=connect&shop_id=' . $shopId . '&sec=' . rawurlencode($_SESSION ['admin_user'] ['admin_key']);
            $h .= '<a class="komfortkasse-connect-button" href="' . self::escape($url) . '" target="_blank" rel="noopener" style="display:inline-block;margin:8px 0;padding:5px 14px;background:#1f6fb2;color:#fff;border-radius:3px;text-decoration:none;font-weight:bold">';
            $h .= $connected ? self::text('Neu verbinden', 'Reconnect') : self::text('Mit Komfortkasse verbinden', 'Connect with Komfortkasse');
            $h .= '</a><br>';
            $h .= self::text('Sie melden sich bei Komfortkasse an und best&auml;tigen die Verbindung. Danach f&uuml;llt Komfortkasse die Verbindungsfelder.', 'You log in to Komfortkasse and confirm the connection. Komfortkasse then fills in the connection fields.');
            if ($connected)
                $h .= ' ' . self::text('Neu verbinden ersetzt die bestehende Verbindung dieses Shops.', 'Reconnecting replaces the existing connection of this shop.');
        } else {
            $h .= self::text('Zum Verbinden brauchen Sie das Recht, Plugins zu bearbeiten.', 'To connect, you need the right to edit plugins.');
        }
        if (is_object($store_handler) && $store_handler->store_count > 1) {
            $h .= '<br>' . self::text('Die Verbindung gilt f&uuml;r diesen Shop (Shop-ID ' . $shopId . '). Sollen mehrere Shops ein Komfortkasse-Konto nutzen, tragen Sie deren Shop-IDs in Ihrem Komfortkasse-Account ein und verbinden danach (erneut).', 'The connection applies to this shop (shop ID ' . $shopId . '). If several shops share one Komfortkasse account, enter their shop IDs in your Komfortkasse account and connect (again) afterwards.');
        }
        $h .= '</div>';
        return $h;

    }


    /**
     * Admin page adminHandler.php?load_section=ltc_komfortkasse_connect&plugin=ltc_komfortkasse&pg=connect:
     * creates the pairing token for the shop and outputs the form to Komfortkasse, then exits.
     * adminHandler.php has checked the admin login before.
     *
     * @return void
     */
    public static function sendConnectPage()
    {
        global $xtc_acl, $db;

        $shopId = isset($_GET ['shop_id']) ? $_GET ['shop_id'] : '';
        $sec = isset($_GET ['sec']) ? $_GET ['sec'] : '';
        $valid = is_string($shopId) && preg_match('/^[1-9][0-9]*$/', $shopId) && is_string($sec) && $sec !== '';
        // own checks, also if CSRF protection is turned off in the shop
        $valid = $valid && !empty($_SESSION ['admin_user'] ['admin_key']) && Komfortkasse_Config::hashEquals((string) $_SESSION ['admin_user'] ['admin_key'], $sec);
        $valid = $valid && is_object($xtc_acl) && $xtc_acl->isLoggedIn() && $xtc_acl->checkPermission('plugin_installed', 'edit');

        $shop = $valid ? $db->Execute("select shop_ssl_domain, shop_ssl from " . TABLE_MANDANT_CONFIG . " where shop_id=?", array ((int) $shopId
        )) : false;

        if (!$shop || $shop->EOF) {
            $body = '<p>' . self::text('Der Link ist ung&uuml;ltig. Bitte &ouml;ffnen Sie die Plugin-Einstellungen erneut und klicken Sie dort auf den Button.', 'The link is not valid. Please open the plugin settings again and click the button there.') . '</p>';
        } else {
            // Komfortkasse calls the plugin at <shop URL>plugins/ltc_komfortkasse/, only over https
            $domain = rtrim(preg_replace('#^[a-z]+://#i', '', trim((string) $shop->fields ['shop_ssl_domain'])), '/');
            $shopUrl = 'https://' . $domain . self::getShopPath();
            if (!$shop->fields ['shop_ssl'] || $domain === '') {
                $body = '<p>' . self::text('Der Shop kann nicht verbunden werden, weil SSL f&uuml;r ihn nicht aktiv ist (' . self::escape($domain) . '). Richten Sie f&uuml;r den Shop ein SSL-Zertifikat ein und aktivieren Sie SSL in der Shop-Konfiguration.', 'The shop cannot be connected because SSL is not enabled for it (' . self::escape($domain) . '). Set up an SSL certificate for the shop and enable SSL in the shop configuration.') . '</p>';
            } else {
                $fields = array ('pairingtoken' => Komfortkasse_Config::createPairingToken((int) $shopId),'shopurl' => $shopUrl,'shopsystem' => 'xtcommerce4',
                        'pluginversion' => Komfortkasse::PLUGIN_VER,'shopname' => self::getShopName((int) $shopId)
                );
                $body = '<form id="komfortkasse_connect" method="post" action="' . self::escape(Komfortkasse_Config::CONNECT_URL) . '" accept-charset="UTF-8">' . "\n";
                foreach ($fields as $name => $value)
                    $body .= '<input type="hidden" name="' . self::escape($name) . '" value="' . self::escape($value) . '">' . "\n";
                $body .= '<p>' . self::text('Sie werden zu Komfortkasse weitergeleitet. Melden Sie sich dort an und best&auml;tigen Sie die Verbindung.', 'You are being forwarded to Komfortkasse. Log in there and confirm the connection.') . '</p>' . "\n";
                $body .= '<button type="submit">' . self::text('Weiter zu Komfortkasse', 'Continue to Komfortkasse') . '</button>' . "\n" . '</form>' . "\n";
                $body .= '<script>document.getElementById(\'komfortkasse_connect\').submit();</script>';
            }
        }

        $h = '<!DOCTYPE html>' . "\n" . '<html>' . "\n" . '<head>' . "\n" . '<meta charset="utf-8">' . "\n";
        $h .= '<meta name="referrer" content="no-referrer">' . "\n" . '<meta name="robots" content="noindex">' . "\n";
        $h .= '<title>' . self::text('Mit Komfortkasse verbinden', 'Connect with Komfortkasse') . '</title>' . "\n" . '</head>' . "\n" . '<body>' . "\n" . $body . "\n" . '</body>' . "\n" . '</html>' . "\n";

        // the admin output is buffered; send this page alone
        while ( ob_get_level() > 0 )
            ob_end_clean();
        header('Content-Type: text/html; charset=utf-8');
        // do not send the address of the shop admin to Komfortkasse, do not keep the token
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        echo $h;
        exit();

    }


    // base path of the shop, e.g. / or /shop/ (the admin runs in <path>xtAdmin/)
    private static function getShopPath()
    {
        $path = defined('_SRV_WEB_UPLOAD') ? _SRV_WEB_UPLOAD : '/';
        if ($path === '' || $path [0] !== '/')
            $path = '/' . $path;
        return rtrim($path, '/') . '/';

    }


    private static function getShopName($shopId)
    {
        global $db;
        $name = $db->GetOne("select language_value from " . TABLE_CONFIGURATION_LANG_MULTI . " where config_key='_STORE_NAME' and store_id=? and language_value<>'' order by language_code=? desc", array ($shopId,self::isGerman() ? 'de' : 'en'
        ));
        return is_string($name) ? $name : '';

    }


    private static function isGerman()
    {
        global $language;
        return !is_object($language) || empty($language->code) || $language->code === 'de';

    }


    // text in the language of the admin; the texts use HTML entities
    private static function text($de, $en)
    {
        return self::isGerman() ? $de : $en;

    }


    private static function escape($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

    }
}
