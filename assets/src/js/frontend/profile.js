import courseTab from './profile/course-tab';
import courseStatistics from './profile/statistic';
import recoverOrder from './profile/order-recover';
import profileCoverImage from './profile/cover-image';
import profileAvatarImage from './profile/avatar';
import profileQuizTab from './profile/quiz';
import orderRefund from './profile/order-refund';
import { ViewStudentsModal } from '../admin/courses/view-students-modal';
import { initNavTabsToCenter } from '../utils.js';

profileCoverImage();
profileQuizTab();
courseStatistics();
recoverOrder();
orderRefund();
new ViewStudentsModal();
initNavTabsToCenter( '.lp-profile-nav-tabs, .learn-press-tabs__nav, .learn-press-filters' );

document.addEventListener( 'DOMContentLoaded', function( event ) {
	courseTab();
} );

if ( document.getElementById( 'learnpress-avatar-upload' ) ) {
	profileAvatarImage();
}
