/**
 * Points Earning Notice Block
 *
 * Registers the points earning notice block for WooCommerce checkout page.
 */

// Import WordPress components
import { registerPlugin } from "@wordpress/plugins";

// Import the block
import PointsEarningNoticeBlock from "./points-earning-notice";

// Register the plugin
registerPlugin("sewpgens-points-earning-notice", {
	render: PointsEarningNoticeBlock,
	scope: "woocommerce-checkout",
});
