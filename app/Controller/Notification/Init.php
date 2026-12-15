<?php

namespace DirectoristAppToolkit\Controller\Notification;

use DirectoristAppToolkit\Helper\Traits as HelperTraits;


class Init {

    use HelperTraits\Service_Registrar;

    public function __construct() {
        $this->register_serivces( $this->get_controllers() );
    }

    /**
     * Get the controllers
     * 
     * @return array a list of controllers
     * 
     */
    public static function get_controllers() {
        return [
            Broadcast::class,
            Recipient_Groups::class,
            Message_Notification\Init::class,
            Listing_Notification\Init::class,
            Order_Notification\Init::class,
        ];
    }
}
