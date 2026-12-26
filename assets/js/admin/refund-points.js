jQuery(document).ready(function ($) {
	console.log("Refund points");
	// Add refund points button after manual refund button
	$(".do-manual-refund").after(`
        <button type="button" class="button button-primary do-points-refund tips" data-tip="Refund the order amount in store credits/points">
            Refund in store points
        </button>
    `);

	// Handle points refund button click
	$(document).on("click", ".do-points-refund", function () {
		const orderId = $("#post_ID").val();
		const refundAmount = $("#refund_amount").val();

		if (!orderId) {
			alert("Order ID not found");
			return;
		}

		if (!refundAmount || refundAmount <= 0) {
			alert("Please enter a valid refund amount");
			return;
		}

		// Show confirmation dialog
		if (
			!confirm(
				`Are you sure you want to refund ${refundAmount} in store credits?`
			)
		) {
			return;
		}

		// Make AJAX call to process points refund
		$.ajax({
			url: sewpgensRefundPoints.ajaxUrl,
			type: "POST",
			data: {
				action: "sewpgens_refund_order_points",
				order_id: orderId,
				refund_amount: refundAmount,
				nonce: sewpgensRefundPoints.nonce,
			},
			success: function (response) {
				if (response.success) {
					alert("Order refunded in store credits successfully");
					window.location.reload();
				} else {
					alert(
						response.data.message ||
							"Failed to refund order in store credits"
					);
				}
			},
			error: function () {
				alert("Failed to process refund request");
			},
		});
	});
});
