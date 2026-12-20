<?php
/**
 * Auto-initialize all Module based clases in the plugin.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin;

use Axeptio\Plugin\Admin\Rest\Plugins;
use Axeptio\Plugin\Backend\Settings;
use Axeptio\Plugin\Frontend\Axeptio_Sdk;
use Axeptio\Plugin\Compat\AlpineJS_Wpkses;
use Axeptio\Plugin\Distribution\Delivery;
use Axeptio\Plugin\Distribution\Endpoint;
use Axeptio\Plugin\Frontend\Hook_Modifier;
use Axeptio\Plugin\Frontend\Sdk_Proxy;
use Axeptio\Plugin\Frontend\Sdk_V2;
use Axeptio\Plugin\Init\Activate;
use Axeptio\Plugin\Init\Activation_Hook;
use Axeptio\Plugin\Models\Models;
use Axeptio\Plugin\Third_Party\Page_Cache;
use Axeptio\Plugin\Third_Party\Wp_Rocket;
use ReflectionClass;

/**
 * ModuleInitialization class.
 *
 * @package Axeptio
 */
class Module_Initialization {

	/**
	 * The class instance.
	 *
	 * @var null|ModuleInitialization
	 */
	private static ?Module_Initialization $instance = null;

	/**
	 * Get the instance of the class.
	 *
	 * @return ModuleInitialization
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Override the constructor, we don't want to init it that way.
	 */
	private function __construct() {
		// no-op. This class is a singleton.
	}

	/**
	 * The list of initialized classes.
	 *
	 * @var array
	 */
	protected $classes = array();

	/**
	 * Get all the Axeptio plugin classes.
	 *
	 * @return array
	 */
	protected function get_classes() {
		return array(
			Models::class,
			Activation_Hook::class,
			AlpineJS_Wpkses::class,
			Admin\Pages\Admin_Main::class,
			Axeptio_Sdk::class,
			Hook_Modifier::class,
			Plugins::class,
			Wp_Rocket::class,
			Page_Cache::class,
			Settings::class,
			Sdk_Proxy::class,
			Delivery::class,
			Endpoint::class,
			Sdk_V2::class,
		);
	}

	/**
	 * Initialize all the Axeptio plugin classes.
	 *
	 * @return void
	 */
	public function init_classes() {
		$load_class_order = array();
		foreach ( $this->get_classes() as $class ) {
			// Create a slug for the class name.
			$slug = $this->slugify_class_name( $class );

			// If the class has already been initialized, skip it.
			if ( isset( $this->classes[ $slug ] ) ) {
				continue;
			}

			// Create a new reflection of the class.
			$reflection_class = new ReflectionClass( $class );

			// Using reflection, check if the class can be initialized.
			// If not, skip.
			if ( ! $reflection_class->isInstantiable() ) {
				continue;
			}

			// Make sure the class is a subclass of Module, so we can initialize it.
			if ( ! $reflection_class->isSubclassOf( '\Axeptio\Plugin\Module' ) ) {
				continue;
			}

			// Initialize the class.
			$instantiated_class = new $class();

			// Assign the classes into the order they should be initialized.
			$load_class_order[ intval( $instantiated_class->load_order ) ][] = array(
				'slug'  => $slug,
				'class' => $instantiated_class,
			);
		}

		// Sort the initialized classes by load order.
		ksort( $load_class_order );

		// Loop through the classes and initialize them.
		foreach ( $load_class_order as $class_objects ) {
			foreach ( $class_objects as $class_object ) {
				$class = $class_object['class'];
				$slug  = $class_object['slug'];

				// If the class can be registered, register it.
				if ( $class->can_register() ) {
					// Call its register method.
					$class->register();
					// Store the class in the list of initialized classes.
					$this->classes[ $slug ] = $class;
				}
			}
		}
	}

	/**
	 * Slugify a class name.
	 *
	 * @param string $class_name The class name.
	 *
	 * @return string
	 */
	protected function slugify_class_name( $class_name ) {
		return sanitize_title( str_replace( '\\', '-', $class_name ) );
	}

	/**
	 * Get a class by its full class name, including namespace.
	 *
	 * @param string $class_name The class name & namespace.
	 *
	 * @return false|\Axeptio\Plugin\Module
	 */
	public function get_class( $class_name ) {
		$class_name = $this->slugify_class_name( $class_name );

		if ( isset( $this->classes[ $class_name ] ) ) {
			return $this->classes[ $class_name ];
		}

		return false;
	}

	/**
	 * Get all the initialized classes.
	 *
	 * @return array
	 */
	public function get_all_classes() {
		return $this->classes;
	}
}
