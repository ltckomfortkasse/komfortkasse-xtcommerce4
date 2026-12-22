<?php
defined('_VALID_CALL') or die('Direct Access is not allowed.');

require_once dirname(__FILE__) . '/../Komfortkasse_Admin.php';

/**
 * Komfortkasse
 * Admin section for adminHandler.php?load_section=ltc_komfortkasse_connect&plugin=ltc_komfortkasse&pg=connect,
 * the target of the button "Mit Komfortkasse verbinden" in the plugin settings.
 *
 * @version 1.11.0-xtc4/5/6
 */
class ltc_komfortkasse_connect
{
    public $position;
    public $url_data = array ();
    public $_AdminHandler;


    function setPosition($position)
    {
        $this->position = $position;

    }


    function _getParams()
    {
        return array ();

    }


    function _get($ID = 0)
    {
        $obj = new stdClass();
        $obj->totalCount = 0;
        $obj->data = array ();
        return $obj;

    }


    function connect($data = null)
    {
        if ($this->position != 'admin')
            die();
        Komfortkasse_Admin::sendConnectPage();

    }
}
