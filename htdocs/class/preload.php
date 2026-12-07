<?php
/**
 * Xoops Preload Classes
 *
 * You may not change or alter any portion of this comment or credits
 * of supporting developers from this source code or any supporting source code
 * which is considered copyrighted (c) material of the original comment or credit authors.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             kernel
 * @subpackage          class
 * @since               2.4.0
 * @author              trabis <lusopoemas@gmail.com>
 * @deprecated          To be deprecated in XOOPS 3
 */

/**
 * XOOPS preload implemented in XOOPS is different from methods defined in this class, thus module developers are advised to be careful if you use current preload methods
 */

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

XoopsLoad::load('XoopsLists');
XoopsLoad::load('XoopsCache');

/**
 * Class for handling events
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             kernel
 * @subpackage          class
 * @author              trabis <lusopoemas@gmail.com>
 */
class XoopsPreload
{
    /**
     * @var array $_preloads array containing information about the event observers
     */
    public $_preloads = [];

    /**
     * @var array $_events array containing the events that are being observed
     */
    public $_events = [];

    /**
     * Constructor
     *
     */
    protected function __construct()
    {
        $this->setPreloads();
        $this->setEvents();
    }

    /**
     * Allow one instance only!
     *
     * @return object
     */
    public static function getInstance()
    {
        static $instance = false;
        if (!$instance) {
            $instance = new XoopsPreload();
        }

        return $instance;
    }

    /**
     * Get available preloads information and set them to go!
     *
     * @return void
     */
    public function setPreloads()
    {
        $modules_list = XoopsCache::read('system_modules_active');
        if (!is_array($modules_list) || [] === $modules_list) {
            // The entry is gone (cache files deleted, entry expired, folder cleared by a
            // wizard). Listeners cannot be added later in this request: the first events
            // fire before the database layer exists, and Protector's pre- and postcheck
            // include each other when only the later events reach them. The list stays
            // with this request; xoops_getActiveModules() writes the entry again later,
            // as before, so an older read never replaces a list an administrator just saved.
            $modules_list = $this->readActiveModules();
        }
        if ($modules_list) {
            $i = 0;
            foreach ($modules_list as $module) {
                if (is_dir($dir = XOOPS_ROOT_PATH . "/modules/{$module}/preloads/")) {
                    $file_list = XoopsLists::getFileListAsArray($dir);
                    foreach ($file_list as $file) {
                        if (preg_match('/(\.php)$/i', $file)) {
                            $file = substr($file, 0, -4);
                            if ('index' !== $file) {
                                $this->_preloads[$i]['module'] = $module;
                                $this->_preloads[$i]['file'] = $file;
                                ++$i;
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * The directory names of the active modules, read from the database
     *
     * The same list, in the same order (weight, then mid), as xoops_setActiveModules().
     * It runs before the database layer is loaded, so it opens a short mysqli connection
     * of its own with a fixed query: loading XoopsDatabase here would make Protector's
     * precheck behave as if it ran after the connection. It connects as
     * XoopsMySQLDatabase::connect() does (persistent when XOOPS_DB_PCONNECT is 1, the
     * configured charset), so it reuses the same pooled connection.
     *
     * @return string[] empty when the database settings are missing or the read fails
     */
    protected function readActiveModules(): array
    {
        foreach (['XOOPS_DB_HOST', 'XOOPS_DB_USER', 'XOOPS_DB_PASS', 'XOOPS_DB_NAME', 'XOOPS_DB_PREFIX'] as $setting) {
            if (!defined($setting)) {
                return [];
            }
        }
        if (!extension_loaded('mysqli')) {
            return [];
        }
        $reportMode = null;
        $connection = null;
        $modules    = [];
        // Nothing may be printed: the XOOPS error handler does not exist yet. Failures
        // become exceptions, and the warnings mysqli raises in spite of that (a persistent
        // host where persistent connections are off) are dropped for this read only.
        set_error_handler(static fn (): bool => true);
        try {
            $reportMode = (new mysqli_driver())->report_mode;
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $link = mysqli_init();
            if (false !== $link) {
                $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
                $host = (defined('XOOPS_DB_PCONNECT') && 1 == XOOPS_DB_PCONNECT ? 'p:' : '') . XOOPS_DB_HOST;
                $link->real_connect($host, XOOPS_DB_USER, XOOPS_DB_PASS, XOOPS_DB_NAME);
                $connection = $link;
                if (defined('XOOPS_DB_CHARSET') && '' !== XOOPS_DB_CHARSET) {
                    $connection->set_charset(XOOPS_DB_CHARSET);
                }
                $result     = $connection->query(
                    'SELECT `dirname` FROM `' . XOOPS_DB_PREFIX . '_modules` WHERE `isactive` = 1 ORDER BY `weight` ASC, `mid` ASC'
                );
                if ($result instanceof mysqli_result) {
                    while (null !== ($row = $result->fetch_row())) {
                        if (is_string($row[0] ?? null) && '' !== $row[0]) {
                            $modules[] = $row[0];
                        }
                    }
                    $result->free();
                }
            }
        } catch (\Throwable) {
            // Unreachable server, missing table (installer), refused login: run without
            // module preloads, as before; the main connection reports the real failure.
            $modules = [];
        } finally {
            if (null !== $connection) {
                try {
                    $connection->close();
                } catch (\Throwable) {
                    // The list is already read; a failed close changes nothing.
                }
            }
            if (null !== $reportMode) {
                mysqli_report($reportMode);
            }
            restore_error_handler();
        }

        return $modules;
    }

    /**
     * Get available events and set them to go!
     *
     * @return void
     */
    public function setEvents()
    {
        foreach ($this->_preloads as $preload) {
            include_once XOOPS_ROOT_PATH . '/modules/' . $preload['module'] . '/preloads/' . $preload['file'] . '.php';
            $class_name = ucfirst($preload['module']) . ucfirst($preload['file']) . 'Preload';
            if (!class_exists($class_name)) {
                continue;
            }
            $class_methods = get_class_methods($class_name);
            foreach ($class_methods as $method) {
                if (strpos($method, 'event') === 0) {
                    $event_name                   = strtolower(str_replace('event', '', $method));
                    $event                        = ['class_name' => $class_name, 'method' => $method];
                    $this->_events[$event_name][] = $event;
                }
            }
        }
    }

    /**
     * Triggers a specific event
     *
     * @param string $event_name Name of the event to trigger
     * @param array  $args       Method arguments
     *
     * @return void
     */
    public function triggerEvent($event_name, $args = [])
    {
        $event_name = strtolower(str_replace('.', '', $event_name));
        if (isset($this->_events[$event_name])) {
            foreach ($this->_events[$event_name] as $event) {
                call_user_func([$event['class_name'], $event['method']], $args);
            }
        }
    }
}

/**
 * XoopsPreloadItem
 *
 * Class which is extended by any preload item.
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             kernel
 * @subpackage          class
 * @author              trabis <lusopoemas@gmail.com>
 */
class XoopsPreloadItem
{
    /**
     * XoopsPreloadItem constructor.
     */
    public function __construct() {}
}
