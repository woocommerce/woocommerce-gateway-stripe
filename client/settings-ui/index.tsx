import { createRoot } from 'react-dom/client';
import SettingsPage from './settings-page';
import ConnectStripeAccount from 'wcstripe/settings/connect-stripe-account';

const settingsContainer = document.getElementById(
	'wc-stripe-account-settings-container'
);
const newAccountContainer = document.getElementById(
	'wc-stripe-new-account-container'
);

if ( settingsContainer ) {
	const paymentsUrl =
		settingsContainer.dataset.paymentsUrl ??
		'admin.php?page=wc-settings&tab=checkout';
	createRoot( settingsContainer ).render(
		<SettingsPage paymentsUrl={ paymentsUrl } />
	);
}

// Onboarding isn't part of the redesign yet, so stores without keys keep the existing connect screen.
if ( newAccountContainer ) {
	createRoot( newAccountContainer ).render( <ConnectStripeAccount /> );
}
