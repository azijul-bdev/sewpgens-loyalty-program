// WPC Composite Products recalculates the kit price before this script's ready
// handler, so the listener has to be attached as soon as the file runs.
jQuery(document).on("wooco_calc_price", function (event, total, totalRegular, totalHtml, $wrap) {
	if (typeof sewpgensCompositePoints === "undefined" || !$wrap || !$wrap.length) {
		return;
	}

	var productId = parseInt($wrap.attr("data-id"), 10);
	var config = sewpgensCompositePoints[productId];
	if (!config) {
		return;
	}

	var price = parseFloat(total);
	if (isNaN(price) || price < 0) {
		return;
	}

	var raw = Math.round(price * parseFloat(config.perUnit) * 1e6) / 1e6;
	var points = config.rounding === "floor" ? Math.floor(raw) : Math.ceil(raw);
	var $notice = jQuery('.sewpgens-product-single-earning-notice[data-product-id="' + productId + '"]');
	if (!$notice.length) {
		return;
	}

	if (points <= 0) {
		$notice.hide().attr("data-points", 0);
		return;
	}

	var label = points === 1 ? config.pointsLabelSingular : config.pointsLabelPlural;
	var message = String(config.template)
		.split("{{points}}").join(String(points))
		.split("{{points_label}}").join(label)
		.split("{{product_price}}").join(totalHtml || "");

	$notice.find(".sewpgens-product-single-earning-text").html(message);
	$notice.attr("data-points", points).show();
});

jQuery(function ($) {
	"use strict";

	const Seative_Points_Frontend = {
		init: function () {
			$(document.body).on("updated_checkout", this.initCheckbox);
			$(document.body).on("updated_checkout", this.applyButtonStyling);
			$(".sewpgens-loyalty-action-link.social-action").on(
				"click",
				this.handleSocialAction
			);
			$(".sewpgens-loyalty-button[data-redeem-id]").on(
				"click",
				this.handleRedeemAction
			);

			// Initialize click-to-copy for coupon codes
			$(document).on(
				"click",
				".sewpgens-loyalty-button.coupon-code",
				this.handleCouponCodeCopy
			);

			// Initialize rank reward claim buttons
			$(document).on(
				"click",
				".sewpgens-loyalty-claim-rewards-btn",
				this.handleClaimRankRewards
			);

			// Initialize points conversion in cart
			this.initPointsConversion();

			// Initialize variation points update on single product page
			this.initVariationPoints();

			// Initialize tabs
			this.initTabs();

			// Initialize accordion
			this.initAccordion();

			// Handle copy link functionality
			$(document).on("click", ".sewpgens-loyalty-copy-link", function (e) {
				e.preventDefault();
				const link = $(this).data("link");
				navigator.clipboard
					.writeText(link)
					.then(() => {
						const $button = $(this);
						const originalText = $button.text();
						$button.text("Copied!");
						setTimeout(() => {
							$button.text(originalText);
						}, 2000);
					})
					.catch((err) => {
						console.error("Failed to copy text: ", err);
					});
			});
		},

		initAccordion: function () {
			$(document).on("click", ".sewpgens-accordion h3", function (e) {
				e.preventDefault();
				const $accordion = $(this).closest(".sewpgens-accordion");
				const $inner = $accordion.find(".sewpgens-accordion-inner");
				const $caret = $accordion.find(".caret");

				$accordion.toggleClass("show");
				$inner.slideToggle(300);
				$caret.css(
					"transform",
					$accordion.hasClass("show") ? "rotate(180deg)" : "rotate(0)"
				);
			});
		},

		initVariationPoints: function () {
			// Check if we have variation points data
			if (typeof sewpgensVariationPoints === "undefined") return;

			var data = sewpgensVariationPoints;
			var $notice = $(".sewpgens-product-single-earning-notice");
			var $text = $notice.find(".sewpgens-product-single-earning-text");

			if (!$notice.length || !$text.length) return;

			// When a variation is selected, update the points notice
			$(".variations_form").on("found_variation", function (event, variation) {
				var variationId = variation.variation_id;

				if (data.variationPoints[variationId]) {
					$text.html(data.variationPoints[variationId].message);
					$notice.show();
				} else {
					// Variation has no points (disabled or zero) - hide the notice
					$notice.hide();
				}
			});

			// When variation selection is reset, restore default message
			$(".variations_form").on("reset_data", function () {
				$text.html(data.defaultMessage);
				$notice.show();
			});
		},

		applyButtonStyling: function () {
			// Check if we have the conversion data
			if (typeof loyaltyPointsConversion === "undefined") return;

			// Set button color from branding
			$(".sewpgens-loyalty-apply-discount-btn").css(
				"background-color",
				loyaltyPointsConversion.primaryColor
			);
		},

		initPointsConversion: function () {
			// Check if we have the conversion data
			if (typeof loyaltyPointsConversion === "undefined") return;

			// Apply button styling
			this.applyButtonStyling();

			// Handle points input change
			$(document).on("input", ".sewpgens-points-redemption-block .sewpgens-loyalty-points-input", function () {
				const $block = $(this).closest(".sewpgens-points-redemption-block");
				const points = parseFloat($(this).val()) || 0;
				const conversionRate = loyaltyPointsConversion.conversionRate;
				const cartTotal = parseFloat(loyaltyPointsConversion.cartTotal);

				// Calculate discount with proper decimal handling
				let discount =
					(points / conversionRate.points) * conversionRate.value;

				// Cap discount at cart total
				if (discount > cartTotal) {
					discount = cartTotal;
					// Update input to reflect max points that can be used
					const maxPoints = Math.ceil(
						(cartTotal / conversionRate.value) *
							conversionRate.points
					);
					$(this).val(maxPoints);
				}

				// Ensure discount is a number before using toFixed
				discount = Number(discount);

				// Update the displayed discount amount (scoped to this block)
				$block.find(".sewpgens-loyalty-discount-amount").text(
					// Use WooCommerce's currency format if available
					typeof woocommerce_price_format === "function"
						? woocommerce_price_format(discount.toFixed(2))
						: discount.toFixed(2)
				);
			});

			// Handle apply discount button click - use event delegation
			$(document.body).on(
				"click",
				".sewpgens-loyalty-apply-discount-btn",
				function () {
					const $button = $(this);
					const $block = $button.closest(".sewpgens-points-redemption-block");
					const points =
						parseInt($block.find(".sewpgens-loyalty-points-input").val()) || 0;
					const conversionRate =
						loyaltyPointsConversion.conversionRate;

					// Validate points
					if (points < conversionRate.minPoints) {
						alert(loyaltyPointsConversion.minPointsMessage);
						return;
					}

					// Show loading state
					$button
						.prop("disabled", true)
						.text(loyaltyPointsConversion.applyingText);

					// Call AJAX to apply discount
					$.ajax({
						url: loyalty_points.ajax_url,
						type: "POST",
						data: {
							action: "apply_points_discount",
							nonce: loyaltyPointsConversion.nonce,
							points: points,
						},
						success: function (response) {
							if (response.success) {
								if ($button.closest('.sewpgens-cart-points-redemption').length) {
									window.location.reload();
								} else {
									$(document.body).trigger('update_checkout');
								}
							} else {
								alert(loyaltyPointsConversion.errorText);
								$button.prop("disabled", false).text(loyaltyPointsConversion.applyDiscountText);
							}
						},
						error: function () {
							alert(loyaltyPointsConversion.errorText);
							$button.prop("disabled", false).text(loyaltyPointsConversion.applyDiscountText);
						}
					});
				}
			);

			// Handle remove discount button click
			$(document.body).on(
				"click",
				".sewpgens-loyalty-remove-discount-btn",
				function () {
					const $button = $(this);

					// Show loading state
					$button
						.prop("disabled", true)
						.text(loyaltyPointsConversion.removingText);

					// Call AJAX to remove discount
					$.ajax({
						url: loyalty_points.ajax_url,
						type: "POST",
						data: {
							action: "remove_points_discount",
							nonce: loyaltyPointsConversion.nonce,
						},
						success: function (response) {
							if (response.success) {
								if ($button.closest('.sewpgens-cart-points-redemption').length) {
									window.location.reload();
								} else {
									$(document.body).trigger('update_checkout');
								}
							} else {
								alert(loyaltyPointsConversion.errorText);
								$button.prop("disabled", false).text(loyaltyPointsConversion.removeDiscountText);
							}
						},
						error: function () {
							alert(loyaltyPointsConversion.errorText);
							$button.prop("disabled", false).text(loyaltyPointsConversion.removeDiscountText);
						}
					});
				}
			);
		},

		initTabs: function () {
			const $tabs = $(".sewpgens-loyalty-tabs [data-tab]");
			const $content = $("[data-tab-content]");

			// Hide all content except active on init
			$content.hide();

			// Show the content for the tab that has the "tab-active" class
			const $activeTab = $tabs.filter(".tab-active");
			if ($activeTab.length) {
				const activeTabName = $activeTab.data("tab");
				$(`[data-tab-content="${activeTabName}"]`).show();
			} else {
				// Fallback to first visible tab if none is marked active
				const firstTab = $tabs.first().data("tab");
				$(`[data-tab-content="${firstTab}"]`).show();
				$tabs.first().addClass("tab-active");
			}

			$tabs.on("click keypress", function (e) {
				// Handle both click and keyboard events (Enter key)
				if (e.type === "keypress" && e.which !== 13) return;

				const tab = $(this).data("tab");

				// Update active state
				$tabs.removeClass("tab-active");
				$(this).addClass("tab-active");

				// Show selected content
				$content.hide();
				$(`[data-tab-content="${tab}"]`).show();
			});
		},

		handleSocialAction: function (e) {
			e.preventDefault();
			const button = $(this);
			const action = button.data("action");
			const url = button.data("url");

			// Check if action is defined
			if (!action) {
				console.error("Social action is undefined");
				return;
			}

			// Open URL in new window
			window.open(url, "_blank");

			// Silently start countdown
			button.prop("disabled", true);

			setTimeout(function () {
				// Award points after 10 seconds
				$.ajax({
					url: loyalty_points.ajax_url,
					type: "POST",
					data: {
						action: "sewpgens_loyalty_social_action",
						nonce: loyalty_points.nonce,
						social_action: action,
					},
					success: function (response) {
						if (response.success) {
							button.replaceWith(
								'<span class="sewpgens-loyalty-completed-action">' +
									loyalty_points.i18n.completed +
									"</span>"
							);
							location.reload();
						} else {
							button.prop("disabled", false);
							alert(response.data);
						}
					},
					error: function () {
						button.prop("disabled", false);
						alert(loyalty_points.i18n.error);
					},
				});
			}, 10000);
		},

		handleRedeemAction: function (e) {
			e.preventDefault();
			const $button = $(this);
			const redeemId = $button.data("redeem-id");

			if ($button.prop("disabled")) {
				return;
			}

			// Get the reward title from the button's parent element before replacing it
			const rewardTitle = $button
				.closest("li")
				.find(".sewpgens-loyalty-listing-title")
				.text()
				.trim();

			// Replace button with spinner
			const buttonText = $button.text();
			$button
				.html('<div class="sewpgens-loyalty-spinner"></div>')
				.addClass("redeeming");

			$.ajax({
				url: loyalty_points.ajax_url,
				type: "POST",
				data: {
					action: "sewpgens_redeem_points",
					nonce: loyalty_points.nonce,
					redeem_id: redeemId,
				},
				success: function (response) {
					if (response.success) {
						// Ensure coupon code is displayed exactly as received
						const couponCode = response.data.coupon_code;

						// Replace button with coupon code span (not a button anymore)
						const $couponElement =
							$(`<span class="sewpgens-loyalty-button available coupon-code"
							data-code="${couponCode}"
							data-original-text="${couponCode}"
							title="Click to copy">${couponCode}</span>`);

						$button.replaceWith($couponElement);

						// Add new reward to rewards tab
						const newReward = `
							<li>
								<div class="sewpgens-loyalty-listing-redeem-info">
									<div class="sewpgens-loyalty-reward-icon">
										<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor">
											<path stroke-linecap="round" stroke-linejoin="round" d="M16.5 6v.75m0 3v.75m0 3v.75m0 3V18m-9-5.25h5.25M7.5 15h3M3.375 5.25c-.621 0-1.125.504-1.125 1.125v3.026a2.999 2.999 0 010 5.198v3.026c0 .621.504 1.125 1.125 1.125h17.25c.621 0 1.125-.504 1.125-1.125v-3.026a2.999 2.999 0 010-5.198V6.375c0-.621-.504-1.125-1.125-1.125H3.375z"></path>
										</svg>
									</div>
									<div>
										<div class="sewpgens-loyalty-listing-title">${
											rewardTitle ||
											response.data.title ||
											"Reward"
										}</div>
										<div class="sewpgens-loyalty-listing-cost">
											<span class="sewpgens-loyalty-reward-amount">${response.data.amount}</span>
											${
												response.data.expires
													? `<span class="sewpgens-loyalty-reward-expiry">Expires: ${response.data.expires}</span>`
													: ""
											}
										</div>
									</div>
								</div>
								<span class="sewpgens-loyalty-button available coupon-code" data-code="${couponCode}"
								data-original-text="${couponCode}"
								title="Click to copy">${couponCode}</span>
							</li>`;

						// Add new reward to list
						const $rewardsList = $(
							'[data-tab-content="rewards"] .sewpgens-loyalty-listing-redeem'
						);

						// If rewards tab doesn't exist yet, create it
						if (!$('[data-tab="rewards"]').length) {
							// Add tab button
							// $(".sewpgens-loyalty-tabs").append(
							// 	'<span tabindex="0" class="" role="button" data-tab="rewards">My Rewards</span>'
							// );
							// // Add rewards container
							// $(".rewards-listing").append(`
							// 	<ul class="sewpgens-loyalty-listing-rewards" data-tab-content="rewards">
							// 		${newReward}
							// 	</ul>
							// `);
						} else {
							// Just add new reward to existing list
							$rewardsList.prepend(newReward);
						}

						// Update points display without refresh
						const currentPoints = parseInt(
							$(".sewpgens-loyalty-points-box-value").text()
						);
						const redeemedPoints = parseInt(
							$couponElement
								.closest("li")
								.find(".sewpgens-loyalty-listing-cost")
								.text()
						);
						$(".sewpgens-loyalty-points-box-value").text(
							currentPoints - redeemedPoints
						);
					} else {
						// Restore button if error
						$button.removeClass("redeeming").text(buttonText);
						alert(response.data.message);
					}
				},
				error: function () {
					// Restore button if error
					$button.removeClass("redeeming").text(buttonText);
					alert(loyalty_points.i18n.error);
				},
			});
		},

		handleCouponCodeCopy: function (e) {
			const $element = $(this);
			// Get the exact code from data attribute to preserve case
			const code = $element.data("code") || $element.text().trim();

			// Prevent default action and stop propagation
			if (e) {
				e.preventDefault();
				e.stopPropagation();
			}

			// Store the original text and code
			if (!$element.data("original-text")) {
				$element.data("original-text", code);
			}
			const originalText = $element.data("original-text");
			const originalTitle = $element.attr("title") || "Click to copy";

			// Create temporary input for copying
			const tempInput = $("<input>");
			$("body").append(tempInput);
			tempInput.val(code).select();
			document.execCommand("copy");
			tempInput.remove();

			// Show visual feedback
			$element.text("Copied!").attr("title", "Copied to clipboard!");

			// Restore original text after delay
			setTimeout(function () {
				$element.text(originalText).attr("title", originalTitle);
			}, 1500);

			// Prevent event propagation
			return false;
		},

		handleClaimRankRewards: function (e) {
			console.log("handleClaimRankRewards");
			e.preventDefault();
			const $button = $(this);
			const rankId = $button.data("rank-id");
			const nonce = $button.data("nonce");

			if ($button.prop("disabled") || $button.hasClass("claiming")) {
				return;
			}

			// Store original button text and add loading state
			const originalText = $button.text();
			$button
				.addClass("claiming")
				.prop("disabled", true)
				.html('<div class="sewpgens-loyalty-spinner"></div> ' + (loyalty_points.i18n.claiming || 'Claiming...'));

			$.ajax({
				url: loyalty_points.ajax_url,
				type: "POST",
				data: {
					action: "sewpgens_claim_rank_rewards",
					rank_id: rankId,
					nonce: nonce,
				},
				success: function (response) {
					if (response.success) {
						// Show success message
						alert(response.data.message);

						// Update button to show claimed state
						$button
							.removeClass("claiming")
							.addClass("claimed")
							.prop("disabled", true)
							.text(loyalty_points.i18n.claimed || "Claimed");

						// Add new rewards to rewards tab if any coupons were created
						if (response.data.rewards && response.data.rewards.length > 0) {
							const $rewardsList = $(
								'[data-tab-content="rewards"] .sewpgens-loyalty-listing-redeem'
							);

							response.data.rewards.forEach(function(reward) {
								if (reward.coupon_code) {
									const newReward = `
										<li>
											<div class="sewpgens-loyalty-listing-redeem-info">
												<div class="sewpgens-loyalty-reward-icon">
													<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor">
														<path stroke-linecap="round" stroke-linejoin="round" d="M16.5 6v.75m0 3v.75m0 3v.75m0 3V18m-9-5.25h5.25M7.5 15h3M3.375 5.25c-.621 0-1.125.504-1.125 1.125v3.026a2.999 2.999 0 010 5.198v3.026c0 .621.504 1.125 1.125 1.125h17.25c.621 0 1.125-.504 1.125-1.125v-3.026a2.999 2.999 0 010-5.198V6.375c0-.621-.504-1.125-1.125-1.125H3.375z"></path>
													</svg>
												</div>
												<div>
													<div class="sewpgens-loyalty-listing-title">${reward.title}</div>
													<div class="sewpgens-loyalty-listing-cost">
														<span class="sewpgens-loyalty-reward-amount">${reward.description || 'Rank Reward'}</span>
													</div>
												</div>
											</div>
											<span class="sewpgens-loyalty-button available coupon-code" data-code="${reward.coupon_code}"
											data-original-text="${reward.coupon_code}"
											title="Click to copy">${reward.coupon_code}</span>
										</li>`;

									// Add new reward to existing list
									if ($rewardsList.length) {
										$rewardsList.prepend(newReward);
									}
								}
							});
						}

						// Show warnings if any
						if (response.data.warnings && response.data.warnings.length > 0) {
							const warningMsg = (loyalty_points.i18n.some_rewards_issues || "Some rewards had issues:") + "\n" + response.data.warnings.join("\n");
							setTimeout(() => alert(warningMsg), 1000);
						}
					} else {
						// Show error message
						alert(response.data.message || loyalty_points.i18n.claim_failed || "Failed to claim rewards.");

						// Restore button
						$button
							.removeClass("claiming")
							.prop("disabled", false)
							.text(originalText);
					}
				},
				error: function () {
					// Show generic error
					alert(loyalty_points.i18n.claim_error || "An error occurred while claiming rewards. Please try again.");

					// Restore button
					$button
						.removeClass("claiming")
						.prop("disabled", false)
						.text(originalText);
				},
			});
		},
	};

	Seative_Points_Frontend.init();
});
