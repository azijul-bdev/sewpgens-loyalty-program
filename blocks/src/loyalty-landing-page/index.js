/**
 * Loyalty Landing Page Block
 */
import { registerBlockType } from "@wordpress/blocks";
import { __ } from "@wordpress/i18n";

// Import the block edit and save components
import Edit from "./edit";
import Save from "./save";

// Import block metadata
import metadata from "./block.json";

// Import editor styles
import "./editor.scss";

// Register the block
registerBlockType(metadata.name, {
	...metadata,
	edit: Edit,
	save: Save,
});
