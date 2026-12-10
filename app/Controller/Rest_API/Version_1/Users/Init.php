<?php
/**
 * Initialize Users Routes
 *
 * @package DirectoristAppToolkit\Controller\Rest_API\Version_1
 * @version  2.0.0
 */

namespace DirectoristAppToolkit\Controller\Rest_API\Version_1\Users;

defined( 'ABSPATH' ) || exit;

use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use DirectoristAppToolkit\Helper\Traits as HelperTraits;


class Init {

    use HelperTraits\Rest_Route_Registrar;

    public function __construct() {
        Device_Tokens::maybe_install();
        Notifications_Repository::maybe_install();
        $this->register_rest_routes( $this->get_controllers() );
    }

    /**
     * Get the controllers
     * 
     * @return array a list of controllers
     * 
     */
    public static function get_controllers() {
        return [
            User_Meta::class,
            Device_Tokens::class,
            Notifications::class,
        ];
    }
}
