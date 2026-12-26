/**
 * Points Checkout Block Component
 *
 * Renders a loyalty points redemption component in the WooCommerce checkout.
 */

// Import required dependencies
import { useEffect, useState } from "@wordpress/element";

const PointsCheckoutBlock = () => {
	const [isLoading, setIsLoading] = useState(false);
	const [blockInitialized, setBlockInitialized] = useState(false);
	const [pointsData, setPointsData] = useState(null);
	const [isOpen, setIsOpen] = useState(false);
	const [pointsToApply, setPointsToApply] = useState("");
	const [errorMessage, setErrorMessage] = useState("");
	const [couponApplied, setCouponApplied] = useState(false);

	useEffect(() => {
		if (window.loyaltyPointsConversion) {
			setPointsData(window.loyaltyPointsConversion);
			setPointsToApply(window.loyaltyPointsConversion.usablePoints || "");
			setIsOpen(window.loyaltyPointsConversion.autoOpenPointsRedemption || false);
		}
	}, []);

	useEffect(() => {
		const checkWooCommerceBlocks = () => {
			if (window.wc?.blocksCheckout?.ExperimentalOrderMeta) {
				setBlockInitialized(true);
			} else {
				setTimeout(checkWooCommerceBlocks, 500);
			}
		};
		checkWooCommerceBlocks();
		return () => setBlockInitialized(false);
	}, []);

	useEffect(() => {
		if(!couponApplied) {
			setPointsData(prevData => {
				// Preserve all original data from window.loyaltyPointsConversion
				const baseData = window.loyaltyPointsConversion || prevData || {};
				return {
					...baseData,
					points_applied: false,
					applied_points: 0,
					applied_amount: 0
				};
			});
		} else {
			setPointsData(prevData => {
				// Preserve all original data from window.loyaltyPointsConversion
				const baseData = window.loyaltyPointsConversion || prevData || {};
				return {
					...baseData,
					points_applied: true,
					applied_points: parseInt(pointsToApply),
					applied_amount: pointsData?.applied_amount || 0
				};
			});
		}
	}, [couponApplied]);

	const toggleAccordion = (e) => {
		e.stopPropagation();
		setIsOpen(!isOpen);
	};

	const handlePointsAction = async (e) => {
		e.stopPropagation();
		setIsLoading(true);
		setErrorMessage("");

		try {
			const { extensionCartUpdate } = window.wc.blocksCheckout;

			const result = await extensionCartUpdate({
				namespace: 'sewpgens-loyalty-program',
				data: {
					points: !pointsData.points_applied ? pointsToApply : 0
				}
			});

			if (pointsData.points_applied) {
				setPointsData({
					...pointsData,
					points_applied: false,
					applied_points: 0,
					applied_amount: 0
				});
			} else {
				setPointsData({
					...pointsData,
					points_applied: true,
					applied_points: parseInt(pointsToApply),
					applied_amount: result.data?.amount || 0
				});
			}
		} catch (error) {
			console.error("Points action error:", error);
			setErrorMessage(pointsData.errorText);
		}
		setIsLoading(false);
	};

	// Register coupon filters
	(function waitForWcBlocksAndRegisterFilters() {
		if (
			window.wc &&
			window.wc.blocksCheckout &&
			typeof window.wc.blocksCheckout.registerCheckoutFilters === 'function'
		) {
			const { registerCheckoutFilters } = window.wc.blocksCheckout;
			registerCheckoutFilters('sewpgens-loyalty-program', {
				showRemoveCouponNotice: (value, extensions, args) => {
					if (args?.couponCode && args.couponCode.match(/^loyalty_points_\d+_\d+$/)) {
						setCouponApplied(false);
						return false;
					}
					return value;
				},
				coupons: (coupons) => {
					if (!Array.isArray(coupons)) return coupons;
					return coupons.map((coupon) => {
						if (coupon && coupon.code && coupon.code.match(/^loyalty_points_\d+_\d+$/)) {
							setCouponApplied(true);
							return {
								...coupon,
								label: '🎁 ' + (pointsData?.pointsAppliedText || 'Points Applied'),
							};
						}
						return coupon;
					});
				}
			});
		} else {
			setTimeout(waitForWcBlocksAndRegisterFilters, 100);
		}
	})();

	if (!blockInitialized || !pointsData) return null;

	if (pointsData.hidePointsBoxZeroBalance && pointsData.userPoints <= 0) return null;
	if (!pointsData.conversionRateEnabled) return null;

	const { ExperimentalOrderMeta } = window.wc.blocksCheckout;

	return (
		<ExperimentalOrderMeta>
			<div className="sewpgens-accordion sewpgens-points-redemption-block">
				<div className={`sewpgens-accordion sewpgens-points-checkout-ui ${isOpen ? "show" : ""}`}>
					<h3 onClick={toggleAccordion}>
						<span className="sewpgens-accordion-title">
							{pointsData.applyPointsTitle}
						</span>
						<span className="caret">
							<svg width="12" height="8" viewBox="0 0 12 8" fill="none" xmlns="http://www.w3.org/2000/svg">
								<path d="M1.41 0.590088L6 5.17009L10.59 0.590088L12 2.00009L6 8.00009L0 2.00009L1.41 0.590088Z" fill="#212121"/>
							</svg>
						</span>
					</h3>
					<div className="sewpgens-accordion-inner" style={{ display: isOpen ? "block" : "none" }}>
						<div className="sewpgens-accordion-content">
							{pointsData.points_applied ? (
								<div>
									<p className="sewpgens-points-user-balance">
										<div>
											<strong>{window.loyaltyPointsConversion.applied_points === "0" ? pointsData.applied_points : window.loyaltyPointsConversion.applied_points}</strong>{" "}
											{pointsData.pointsAppliedText}
										</div>
									</p>
									<button
										type="button"
										className="sewpgens-loyalty-button"
										onClick={handlePointsAction}
										disabled={isLoading}
									>
										{isLoading ? pointsData.removingText : pointsData.removeDiscountText}
									</button>
								</div>
							) : !pointsData.isLoggedIn ? (
								<div>
									<p className="sewpgens-points-guest-message">
										{pointsData.guestMessage}
									</p>
									<div className="sewpgens-points-login-button-wrapper">
										<a href={pointsData.signInPageUrl} className="sewpgens-loyalty-button sewpgens-loyalty-login-button">
											{pointsData.loginText}
										</a>
									</div>
								</div>
							) : (
								<div>
									<p className="sewpgens-points-user-balance">
										<div dangerouslySetInnerHTML={{ __html: pointsData.pointsAvailableText }} />
									</p>
									<p className="sewpgens-points-instructions">
										{pointsData.enterPointsText}
									</p>
									<div id="sewpgens_redeem_points" className="sewpgens-redeem-points-form-field sewpgens-checkout-form-button-field">
										<p className="form-row form-row-first sewpgens-form-control-wrapper sewpgens-col-left-half">
											<label htmlFor="points_amount"></label>
											<input
												type="text"
												className="input-text"
												placeholder={pointsData.enterAmountText}
												value={pointsToApply}
												onChange={(e) => {
													e.stopPropagation();
													const value = e.target.value.replace(/[^0-9]/g, "");
													setPointsToApply(value);
													setErrorMessage("");
												}}
											/>
										</p>
										<p className="form-row form-row-last sewpgens-col-left-half sewpgens_points_btn_wrap">
											<label className="sewpgens-form-control-label"></label>
											<button
												type="button"
												className="sewpgens-loyalty-button"
												onClick={handlePointsAction}
												disabled={isLoading || !pointsToApply}
											>
												{isLoading ? pointsData.applyingText : pointsData.applyText}
											</button>
										</p>
									</div>
									{errorMessage && (
										<p className="sewpgens-points-error" style={{ color: "red", marginTop: "10px" }}>
											{errorMessage}
										</p>
									)}
								</div>
							)}
						</div>
					</div>
				</div>
			</div>
		</ExperimentalOrderMeta>
	);
};

export default PointsCheckoutBlock;
