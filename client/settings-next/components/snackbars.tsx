import { useNoticeList, useNotices } from '../data';
import { SnackbarList } from '@wordpress/components';

/**
 * Shows the store's save and error notices.
 *
 * WooCommerce renders `core/notices` as snackbars only on screens it frames with its own header, and the
 * full-page settings screen opts out of that header.
 */
const Snackbars = () => {
	const notices = useNoticeList();
	const { removeNotice } = useNotices();

	return (
		<SnackbarList
			className="wc-stripe-settings-next__snackbars"
			notices={ notices }
			onRemove={ removeNotice }
		/>
	);
};

export default Snackbars;
