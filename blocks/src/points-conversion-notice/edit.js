/**
 * WordPress components that create the necessary UI elements for the block
 */
import { __ } from "@wordpress/i18n";
import { useBlockProps } from "@wordpress/block-editor";

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @param {Object} props               Block props.
 * @param {Object} props.attributes    Block attributes.
 * @param {Object} props.setAttributes Function to set block attributes.
 * @return {WPElement}                 Element to render.
 */
export default function Edit({ attributes, setAttributes }) {
	const blockProps = useBlockProps();

	return (
		<div {...blockProps}>
			<div className="sewpgens-loyalty-block-editor-preview">
				<div className="sewpgens-loyalty-block-editor-icon">
					<span className="dashicons dashicons-money-alt"></span>
				</div>
				<div className="sewpgens-loyalty-block-editor-content">
					<h3>
						{__(
							"Loyalty Points Conversion Notice",
							"sewpgens-loyalty-program"
						)}
					</h3>
					<p>
						{__(
							"This block displays a notice allowing customers to convert their loyalty points to discounts at checkout or cart.",
							"sewpgens-loyalty-program"
						)}
					</p>
					<p className="sewpgens-loyalty-block-editor-note">
						{__(
							"Note: The actual notice will only be visible to logged-in customers with sufficient points when viewing the frontend.",
							"sewpgens-loyalty-program"
						)}
					</p>
				</div>
			</div>
		</div>
	);
}
