/**
 * WordPress dependencies
 */
import { __ } from "@wordpress/i18n";
import { InspectorControls, useBlockProps } from "@wordpress/block-editor";
import { PanelBody, ToggleControl } from "@wordpress/components";

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @param {Object} props               Block props.
 * @param {Object} props.attributes    Block attributes.
 * @param {Function} props.setAttributes Function to set block attributes.
 * @return {WPElement} Element to render.
 */
export default function Edit({ attributes, setAttributes }) {
	const { showPointsHistory, showEarningActions, showRedemption } =
		attributes;
	const blockProps = useBlockProps();

	return (
		<>
			<InspectorControls>
				<PanelBody
					title={__(
						"Display Settings",
						"sewpgens-loyalty-program"
					)}
				>
					<ToggleControl
						label={__(
							"Show Points Balance",
							"sewpgens-loyalty-program"
						)}
						checked={showPointsHistory}
						onChange={(value) =>
							setAttributes({ showPointsHistory: value })
						}
					/>
					<ToggleControl
						label={__(
							"Show Earning Actions",
							"sewpgens-loyalty-program"
						)}
						checked={showEarningActions}
						onChange={(value) =>
							setAttributes({ showEarningActions: value })
						}
					/>
					<ToggleControl
						label={__(
							"Show Redemption Options",
							"sewpgens-loyalty-program"
						)}
						checked={showRedemption}
						onChange={(value) =>
							setAttributes({ showRedemption: value })
						}
					/>
				</PanelBody>
			</InspectorControls>

			<div {...blockProps}>
				<div className="editor-placeholder">
					<h2>
						{__(
							"Loyalty Program",
							"sewpgens-loyalty-program"
						)}
					</h2>
					<p>
						{__(
							"This block will display the loyalty program landing page.",
							"sewpgens-loyalty-program"
						)}
					</p>
					<p>
						{__(
							"The actual content will be rendered using the same template as the shortcode.",
							"sewpgens-loyalty-program"
						)}
					</p>
				</div>
			</div>
		</>
	);
}
