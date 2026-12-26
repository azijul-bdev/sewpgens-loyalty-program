<?php

/**
 * My Account Loyalty Points template
 *
 * This template can be overridden by copying it to yourtheme/sewpgens-loyalty/myaccount-loyalty-points.php.
 *
 * @package Seative_Loyalty
 * @version 1.0.0
 */

defined('ABSPATH') || exit;
?>

<div class="sewpgens-loyalty-myaccount">
	<?php
	// Include earn points template
	WPGL_Template_Loader::get_template('points-page.php');
	?>
</div>