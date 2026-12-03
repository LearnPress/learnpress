import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Editor preview — the frontend is rendered by NotificationsBlockType.
 */
const Edit = () => {
	const blockProps = useBlockProps();
	return (
		<div { ...blockProps }>
			<div className="lp-notifications-preview">
				<i className="lp-icon-bell-o"></i>
				<span>{ __( 'Notifications', 'learnpress' ) }</span>
			</div>
		</div>
	);
};

export const edit = Edit;
