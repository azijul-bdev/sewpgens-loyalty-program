/**
 * Points Checkout Block
 *
 * Registers the points checkout block for WooCommerce checkout page.
 */

// Import WordPress components
import { registerPlugin } from "@wordpress/plugins";

// Import the block
import PointsCheckoutBlock from "./points-checkout";

// Register the plugin
registerPlugin("sewpgens-points-checkout-block", {
	render: PointsCheckoutBlock,
	scope: "woocommerce-checkout",
});
