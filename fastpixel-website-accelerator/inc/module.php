<?php
/**
 * Abstract base class for FastPixel plugin modules loaded from inc/modules/.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Module')) {
    /**
     * Base class every module (files under inc/modules/) extends.
     *
     * On construction the module reads the fastpixel_enabled_modules option to set
     * $this->enabled and then invokes the concrete init() method immediately.
     * Not a singleton; modules are instantiated by inc/cache.php::load_modules().
     */
    abstract class FASTPIXEL_Module
    {
        /** @var bool True when this module's FQCN is listed in fastpixel_enabled_modules. */
        protected $enabled = false;

        /**
         * Resolves the enabled flag from the persisted module list and boots the module.
         */
        public function __construct() {
            $config_instance = FASTPIXEL_Config_Model::get_instance();
            $enabled_modules = $config_instance->get_option('fastpixel_enabled_modules');
            if (in_array(get_class($this), $enabled_modules)) {
                $this->enabled = true;
            }
            //init should be executed immidiately
            $this->init();
        }

        /**
         * Module bootstrap: register hooks, filters or any other side effects.
         *
         * @return void
         */
        abstract public function init();
    }
}
