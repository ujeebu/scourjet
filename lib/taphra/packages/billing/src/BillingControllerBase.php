<?php
namespace Taphra\Billing;

/*
 * Base class for BillingController.
 *
 * Inside the Taphra framework it extends Taphra\Controller, so the router can
 * dispatch a webhook controller like any other controller. Without the
 * framework it is an empty class and the package keeps working alone.
 */
if (class_exists('Taphra\\Controller')) {
    abstract class BillingControllerBase extends \Taphra\Controller
    {
    }
} else {
    abstract class BillingControllerBase
    {
    }
}
