import { __ } from '@wordpress/i18n';
import { Placeholder } from '@wordpress/components';
import { useBlockProps } from '@wordpress/block-editor';

const Edit = ( props ) => {
	const blockProps = useBlockProps();

	return (
		<div { ...blockProps }>
			<div className="items-progress">
				<span className="number">
					<span className="items-completed">43</span> of 86 items
				</span>
				<div className="learn-press-progress">
					<div
						className="learn-press-progress__active"
						data-value="50%"
						style={ { left: '-50%' } }
					></div>
				</div>
			</div>
		</div>
	);
};

export default Edit;
