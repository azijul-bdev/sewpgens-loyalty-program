<?php

/**
 * HTML Email Class
 *
 * @since     1.0.0
 */

defined('ABSPATH') || exit;

class WPGL_HTML_Email
{
	/**
	 * Generate HTML email content
	 *
	 * @param array $settings Email settings
	 * @param array $data Dynamic data to replace in the template
	 * @return string HTML email content
	 */
	/**
	 * Replace placeholders in a string, handling both {{key}} and {{ key }} formats.
	 */
	private static function replace_placeholders($string, $data)
	{
		// Normalize spaces inside {{ }} before replacing
		$string = preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($matches) {
			return '{{' . $matches[1] . '}}';
		}, $string);

		foreach ($data as $key => $value) {
			$string = str_replace('{{' . $key . '}}', $value, $string);
		}

		return $string;
	}

	public static function generate_html_email($settings, $data)
	{
		// Default settings
		$defaults = array(
			'subject' => 'Notification from ' . get_bloginfo('name'),
			'template' => '',
			'buttonLabel' => 'Visit Store',
			'buttonLink' => home_url(),
			'logoUrl' => '',
			'imageUrl' => '',
			'logoWidth' => 200,
			'imageWidth' => 400,
			'title' => 'Notification',
			'primaryColor' => '#2563EB',
		);

		// Merge with defaults
		$settings = wp_parse_args($settings, $defaults);

		// Replace dynamic data in template, button link, and title
		$template = self::replace_placeholders($settings['template'], $data);
		$buttonLink = self::replace_placeholders($settings['buttonLink'], $data);
		$title = self::replace_placeholders($settings['title'], $data);

		// Convert newlines to <br> tags
		$template = nl2br($template);

		// Get store info
		$storeName = get_bloginfo('name');
		$storeUrl = home_url();

		// Start building the HTML email
		ob_start();
?>
		<!DOCTYPE html>
		<html>

		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php echo esc_html($settings['subject']); ?></title>
			<style>
				body {
					font-family: 'Open Sans', helvetica neue, Helvetica, Arial, sans-serif;
					margin: 0;
					padding: 0;
					background-color: #F3F3F3;
				}
			</style>
		</head>

		<body>
			<table width="100%" cellspacing="0" cellpadding="0"
				style="border-collapse: collapse; border-spacing: 0; padding: 0; margin: 0; width: 100%; height: 100%; background-color: #F3F3F3;">
				<tbody>
					<tr>
						<td valign="top" style="padding: 0; margin: 0;">
							<table cellpadding="0" cellspacing="0" align="center"
								style="border-collapse: collapse; border-spacing: 0; width: 100%;">
								<tbody>
									<?php if (!empty($settings['logoUrl'])) : ?>
										<tr>
											<td align="center" style="padding: 30px 0; margin: 0; font-size: 0;">
												<img src="<?php echo esc_url($settings['logoUrl']); ?>" alt=""
													style="display: block; border: 0; outline: none; text-decoration: none; margin: 0 auto;"
													width="<?php echo esc_attr($settings['logoWidth']); ?>">
											</td>
										</tr>
									<?php endif; ?>

									<tr>
										<td align="center" style="padding: 0; margin: 0;">
											<table bgcolor="#ffffff" align="center" cellpadding="0" cellspacing="0"
												style="border-collapse: collapse; border-spacing: 0; background-color: #FFFFFF; width: 600px; border-top: solid 3px <?php echo esc_attr($settings['primaryColor']); ?>;">
												<tbody>
													<tr>
														<td align="left" style="padding: 15px 20px 0 20px; margin: 0;">
															<table cellpadding="0" cellspacing="0" width="100%"
																style="border-collapse: collapse; border-spacing: 0;">
																<tbody>
																	<tr>
																		<td align="center" valign="top"
																			style="padding: 0; margin: 0; width: 560px;">
																			<table cellpadding="0" cellspacing="0" width="100%"
																				role="presentation"
																				style="border-collapse: collapse; border-spacing: 0;">
																				<tbody>
																					<?php if (!empty($settings['imageUrl'])) : ?>
																						<tr>
																							<td align="center"
																								style="padding: 40px 0; margin: 0; font-size: 0;">
																								<img src="<?php echo esc_url($settings['imageUrl']); ?>"
																									alt=""
																									style="display: block; border: 0; outline: none; text-decoration: none; margin: 0 auto;"
																									width="<?php echo esc_attr($settings['imageWidth']); ?>">
																							</td>
																						</tr>
																					<?php endif; ?>

																					<tr>
																						<td align="center"
																							style="padding: 0; margin: 0; padding-bottom: 5px; padding-top: 15px;">
																							<h2
																								style="margin: 0; line-height: 31px; font-family: 'Open Sans', helvetica neue, Helvetica, Arial, sans-serif; font-size: 26px; font-style: normal; font-weight: bold; color: #333333;">
																								<?php echo esc_html($title); ?>
																							</h2>
																						</td>
																					</tr>

																					<tr>
																						<td align="center"
																							style="padding: 20px 0; margin: 0;">
																							<p
																								style="margin: 0; font-family: 'Open Sans', helvetica neue, Helvetica, Arial, sans-serif; line-height: 24px; color: #888888; font-size: 16px; width: 90%; margin-left: auto; margin-right: auto; text-align: left;">
																								<?php echo wp_kses_post($template); ?>
																							</p>
																						</td>
																					</tr>
																				</tbody>
																			</table>
																		</td>
																	</tr>
																</tbody>
															</table>
														</td>
													</tr>

													<tr>
														<td align="left"
															style="padding: 0; margin: 0; padding-bottom: 10px; padding-left: 20px; padding-right: 20px;">
															<table cellpadding="0" cellspacing="0" width="100%"
																style="border-collapse: collapse; border-spacing: 0;">
																<tbody>
																	<tr>
																		<td align="center" valign="top"
																			style="padding: 0; margin: 0; width: 560px;">
																			<table cellpadding="0" cellspacing="0" width="100%"
																				style="border-collapse: separate; border-spacing: 0; border-radius: 5px;"
																				role="presentation">
																				<tbody>
																					<tr>
																						<td align="center"
																							style="padding-bottom: 20px; margin: 0;">
																							<!--[if mso]>
																					<v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?php echo esc_url($buttonLink); ?>" style="height:42px; v-text-anchor:middle; width:200px;" arcsize="50%" stroke="f" fillcolor="<?php echo esc_attr($settings['primaryColor']); ?>">
																						<w:anchorlock/>
																						<center style="color:#ffffff; font-family:'Open Sans', helvetica neue, Helvetica, Arial, sans-serif; font-size:17px; font-weight:normal;">
																							<?php echo esc_html($settings['buttonLabel']); ?>
																						</center>
																					</v:roundrect>
																					<![endif]-->

																							<!--[if !mso]><!-->
																							<a href="<?php echo esc_url($buttonLink); ?>"
																								style="text-decoration: none; color: #FFFFFF; font-size: 17px; display: inline-block; background-color: <?php echo esc_attr($settings['primaryColor']); ?>; border-radius: 50px; font-family: 'Open Sans', helvetica neue, Helvetica, Arial, sans-serif; font-weight: normal; font-style: normal; line-height: 22px; width: auto; text-align: center; padding: 12px 35px; margin-bottom: 10px;"
																								target="_blank">
																								<?php echo esc_html($settings['buttonLabel']); ?>
																							</a>
																							<!--<![endif]-->
																						</td>
																					</tr>
																				</tbody>
																			</table>
																		</td>
																	</tr>
																</tbody>
															</table>
														</td>
													</tr>
												</tbody>
											</table>
										</td>
									</tr>
								</tbody>
							</table>

							<table cellpadding="0" cellspacing="0" align="center"
								style="border-collapse: collapse; border-spacing: 0; width: 100%; background-color: transparent;">
								<tbody>
									<tr>
										<td align="center" style="padding: 0; margin: 0;">
											<table align="center" cellpadding="0" cellspacing="0"
												style="border-collapse: collapse; border-spacing: 0; background-color: transparent; width: 640px;">
												<tbody>
													<tr>
														<td align="left"
															style="padding: 0; margin: 0; padding-top: 20px; padding-left: 20px; padding-right: 20px;">
															<table cellpadding="0" cellspacing="0" width="100%"
																style="border-collapse: collapse; border-spacing: 0;">
																<tbody>
																	<tr>
																		<td align="center" valign="top"
																			style="padding: 0px 10px 10px; color: #777777; font-family: 'Open Sans', Helvetica, Arial, sans-serif; font-size: 12px; font-weight: 400; line-height: 20px; text-align: center;">
																		</td>
																	</tr>
																	<tr>
																		<td height="30"
																			style="font-size: 1px; line-height: 1px;">&nbsp;
																		</td>
																	</tr>
																</tbody>
															</table>
														</td>
													</tr>
												</tbody>
											</table>
										</td>
									</tr>
								</tbody>
							</table>
						</td>
					</tr>
				</tbody>
			</table>
		</body>

		</html>
<?php
		return ob_get_clean();
	}

	/**
	 * Send HTML email
	 *
	 * @param string $to Email recipient
	 * @param array $settings Email settings
	 * @param array $data Dynamic data to replace in the template
	 * @return bool Whether the email was sent successfully
	 */
	public static function send_email($to, $settings, $data)
	{
		$subject = self::replace_placeholders($settings['subject'], $data);

		$html = self::generate_html_email($settings, $data);

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);

		return wp_mail($to, $subject, $html, $headers);
	}

	/**
	 * Generate email preview
	 *
	 * @param array $settings Email settings
	 * @param string $type Email type (points-expiry-warning, reward-redeemed, referral-invite)
	 * @return string HTML email preview
	 */
	public static function generate_preview($settings, $type = '')
	{
		$data = array(
			'user_name' => 'John Doe',
			'points_balance' => '500',
			'store_name' => get_bloginfo('name'),
			'store_url' => home_url(),
			'account_url' => home_url('/my-account/'),
		);

		// Add type-specific data
		if ($type === 'points-expiry-warning') {
			$data['expiry_date'] = date_i18n(get_option('date_format'), strtotime('+30 days'));
			$data['expiration_period'] = get_option('sewpgens_loyalty_points_expiration_period', '365');
		} elseif ($type === 'reward-redeemed') {
			$data['reward_name'] = 'Free Shipping Coupon';
			$data['points_used'] = '100';
			$data['redemption_date'] = date_i18n(get_option('date_format'));
			$data['reward_code'] = 'FREESHIP' . wp_rand(1000, 9999);
		} elseif ($type === 'referral-invite') {
			$data['sender_name'] = 'John Doe';
			$data['sender_email'] = 'john.doe@example.com';
			$data['referral_code'] = 'REFER' . wp_rand(1000, 9999);
			$data['referral_link'] = home_url('?raf=REFER' . wp_rand(1000, 9999));
		} elseif ($type === 'rank-achieved') {
			$data['rank_name'] = __('Gold', WPGENS_LOYALTY_TEXT_DOMAIN);
			$data['rank_rewards'] = "- Free shipping on every order\n- 500 bonus points";
		}

		return self::generate_html_email($settings, $data);
	}
}
