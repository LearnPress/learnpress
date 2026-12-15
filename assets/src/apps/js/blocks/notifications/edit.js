import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';

// Same values as NotificationTemplate::POSITIONS: below/above the bell, opening left/right.
const positions = [
	{ label: __( 'Bottom left', 'learnpress' ), value: 'bottom-left' },
	{ label: __( 'Bottom right', 'learnpress' ), value: 'bottom-right' },
	{ label: __( 'Top left', 'learnpress' ), value: 'top-left' },
	{ label: __( 'Top right', 'learnpress' ), value: 'top-right' },
];

/**
 * Editor preview — the frontend is rendered by NotificationsBlockType.
 */
const Edit = ( { attributes, setAttributes } ) => {
	const blockProps = useBlockProps();
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'learnpress' ) }>
					<SelectControl
						label={ __( 'List position', 'learnpress' ) }
						value={ attributes.position }
						options={ positions }
						onChange={ ( position ) => setAttributes( { position } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<div className="lp-notifications-preview">
					<i className="lp-icon-bell-o"></i>
				</div>
			</div>
		</>
	);
};

export const edit = Edit;
