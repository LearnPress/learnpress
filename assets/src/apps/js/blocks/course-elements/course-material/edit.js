import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

const Edit = ( props ) => {
	const { attributes, setAttributes, context } = props;
	const blockProps = useBlockProps();
	return (
		<>
			<div { ...blockProps }>
				<div className="course-material">
					<h3 className="course-material__title">{ __( 'Course Material', 'learnpress' ) }</h3>
					<div className="lp-list-material">
						<div className="lp-material-skeleton">
							<table className="course-material-table">
								<thead>
									<tr>
										<th className="lp-material-th-file-name">{ __( 'Name', 'learnpress' ) }</th>
										<th className="lp-material-th-file-type">{ __( 'Type', 'learnpress' ) }</th>
										<th className="lp-material-th-file-size">{ __( 'Size', 'learnpress' ) }</th>
										<th className="lp-material-th-file-link">{ __( 'Download', 'learnpress' ) }</th>
									</tr>
								</thead>
								<tbody id="material-file-list">
									<tr className="lp-material-item">
										<td className="lp-material-file-name">Course Materials</td>
										<td className="lp-material-file-type">txt</td>
										<td className="lp-material-file-size">1KB</td>
										<td className="lp-material-file-link">
											<a>
												<i className="lp-icon-file-download btn-download-material"></i>
											</a>
										</td>
									</tr>
								</tbody>
							</table>
							<button className="lp-button lp-loadmore-material">
								{ __( 'Load more', 'learnpress' ) }
							</button>
						</div>
					</div>
				</div>
			</div>
		</>
	);
};

export default Edit;
