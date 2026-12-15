import { useState } from 'react';
import { useAccount, useIsPMCEnabled, useNotices, useTestMode } from '../data';
import { STRIPE_CONNECTION_ID } from './section-ids';
import {
	getCapabilityStatus,
	getSyncStatus,
	getWebhookStatus,
	isModeConnected,
} from './stripe-connection-status';
import type { StatusBadge, StripeMode } from './stripe-connection-status';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
} from '@wordpress/components';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Badge,
	Card,
	CollapsibleCard,
	Link,
	Notice,
	Stack,
	Text,
} from '@wordpress/ui';
import { AccountKeysModal } from 'wcstripe/settings/payment-settings/account-keys-modal';
import DisconnectStripeConfirmationModal from 'wcstripe/settings/payment-settings/disconnect-stripe-confirmation-modal';
import { recordEvent } from 'wcstripe/tracking';
import './stripe-connection.scss';

const ModeSummary = ( {
	isTestMode,
	isSaved,
}: {
	isTestMode: boolean;
	isSaved: boolean;
} ) => {
	if ( ! isSaved ) {
		return isTestMode
			? __(
					'Save your changes to switch your store to test mode. Until then, it keeps accepting real payments.',
					'woocommerce-gateway-stripe'
				)
			: __(
					'Save your changes to switch your store to live mode and start accepting real payments.',
					'woocommerce-gateway-stripe'
				);
	}
	return isTestMode
		? __(
				'Your store is processing test payments, so customers won’t be charged. Switch to live mode when you’re ready to accept real payments.',
				'woocommerce-gateway-stripe'
			)
		: __(
				'Your store is accepting real payments. To test payments without charging customers, switch to test mode.',
				'woocommerce-gateway-stripe'
			);
};

const StatusItem = ( {
	label,
	status,
}: {
	label: string;
	status: StatusBadge;
} ) => (
	<li className="wc-stripe-connection__status">
		<span className="wc-stripe-connection__status-label">{ label }</span>
		<Badge intent={ status.intent }>{ status.label }</Badge>
	</li>
);

interface ManageConnectionMenuProps {
	onConfigure: () => void;
	onRefresh: () => void;
	onDisconnect: () => void;
}

const ManageConnectionMenu = ( {
	onConfigure,
	onRefresh,
	onDisconnect,
}: ManageConnectionMenuProps ) => (
	<DropdownMenu
		icon={ null }
		text={ __( 'Manage connection', 'woocommerce-gateway-stripe' ) }
		// The E2E helpers find this control by "Edit details or disconnect", the legacy menu's label;
		// the label starts with the visible text so voice-control users can still target it.
		label={ __(
			'Manage connection: Edit details or disconnect account',
			'woocommerce-gateway-stripe'
		) }
		toggleProps={ {
			variant: 'secondary',
			size: 'small',
			showTooltip: false,
		} }
		popoverProps={ { placement: 'bottom-end' } }
	>
		{ ( { onClose } ) => (
			<>
				<MenuGroup>
					<MenuItem
						onClick={ () => {
							onClose();
							onConfigure();
						} }
					>
						{ __(
							'Configure connection',
							'woocommerce-gateway-stripe'
						) }
					</MenuItem>
					<MenuItem
						onClick={ () => {
							onClose();
							onRefresh();
						} }
					>
						{ __(
							'Refresh account details',
							'woocommerce-gateway-stripe'
						) }
					</MenuItem>
				</MenuGroup>
				<MenuGroup>
					<MenuItem
						isDestructive
						onClick={ () => {
							onClose();
							onDisconnect();
						} }
					>
						{ __( 'Disconnect', 'woocommerce-gateway-stripe' ) }
					</MenuItem>
				</MenuGroup>
			</>
		) }
	</DropdownMenu>
);

const StripeConnection = () => {
	const [ isTestMode, setTestMode ] = useTestMode();
	const { data, isLoading, refreshAccount } = useAccount();
	const isPMCEnabled = useIsPMCEnabled();
	const { createSuccessNotice } = useNotices();
	const [ keysModalMode, setKeysModalMode ] = useState< StripeMode | null >(
		null
	);
	const [ isDisconnectModalOpen, setIsDisconnectModalOpen ] =
		useState( false );

	const currentMode: StripeMode = isTestMode ? 'test' : 'live';
	const otherMode: StripeMode = isTestMode ? 'live' : 'test';
	// The account response describes the saved mode and is refetched after every save, so a mismatch
	// means the merchant toggled the mode but hasn't saved yet.
	const isModeSaved = isLoading || Boolean( data.testmode ) === isTestMode;
	const account = data.account ?? {};
	const hasAccount = Object.keys( account ).length > 0;
	const webhookStatus = getWebhookStatus( data );

	const onSwitchMode = () => {
		// Switching into a mode with no connected account would leave checkout without keys, so
		// send the merchant to connect one first, as the legacy test mode checkbox requires.
		if ( ! isModeConnected( data, otherMode ) ) {
			setKeysModalMode( otherMode );
			return;
		}
		setTestMode( ! isTestMode );
	};

	const onConfigure = () => {
		if ( ! isModeConnected( data, currentMode ) ) {
			recordEvent( 'wcstripe_reconnect_button_click', {
				source: 'stripe_connection_card',
				mode: currentMode,
			} );
		}
		setKeysModalMode( currentMode );
	};

	const onRefresh = async () => {
		await refreshAccount();
		createSuccessNotice(
			__(
				'Account details reloaded successfully.',
				'woocommerce-gateway-stripe'
			)
		);
	};

	return (
		<CollapsibleCard.Root
			id={ STRIPE_CONNECTION_ID }
			defaultOpen
			className="wc-stripe-settings-next__card wc-stripe-connection"
		>
			<CollapsibleCard.Header>
				<Card.Title>
					{ __( 'Stripe connection', 'woocommerce-gateway-stripe' ) }
				</Card.Title>
			</CollapsibleCard.Header>
			<CollapsibleCard.Content>
				<Stack direction="column" gap="xl">
					<Stack
						direction="column"
						gap="lg"
						className="wc-stripe-connection__mode"
					>
						<Stack direction="column" gap="sm">
							<Stack direction="row" align="center" gap="sm">
								<h3 className="wc-stripe-connection__heading">
									{ isTestMode
										? __(
												'Test mode',
												'woocommerce-gateway-stripe'
											)
										: __(
												'Live mode',
												'woocommerce-gateway-stripe'
											) }
								</h3>
								{ isModeSaved ? (
									<Badge intent="stable">
										{ __(
											'Active',
											'woocommerce-gateway-stripe'
										) }
									</Badge>
								) : (
									<Badge intent="medium">
										{ __(
											'Unsaved',
											'woocommerce-gateway-stripe'
										) }
									</Badge>
								) }
							</Stack>
							<Text
								variant="body-sm"
								className="wc-stripe-settings-next__muted"
							>
								<ModeSummary
									isTestMode={ isTestMode }
									isSaved={ isModeSaved }
								/>
							</Text>
						</Stack>
						<div>
							<Button
								variant="secondary"
								size="compact"
								disabled={ isLoading }
								onClick={ onSwitchMode }
							>
								{ isTestMode
									? __(
											'Switch to live mode',
											'woocommerce-gateway-stripe'
										)
									: __(
											'Switch to test mode',
											'woocommerce-gateway-stripe'
										) }
							</Button>
						</div>
					</Stack>
					{ /* Problems with the account stay outside the collapsed details so they are never hidden. */ }
					{ ! isLoading && ! hasAccount && (
						<Notice.Root intent="error">
							<Notice.Description>
								{ isTestMode
									? __(
											'We couldn’t connect to your account. The test API keys saved for your store may no longer be valid. Use Manage connection to reconnect.',
											'woocommerce-gateway-stripe'
										)
									: __(
											'We couldn’t connect to your account. The live API keys saved for your store may no longer be valid. Use Manage connection to reconnect.',
											'woocommerce-gateway-stripe'
										) }
							</Notice.Description>
						</Notice.Root>
					) }
					{ ! isLoading &&
						hasAccount &&
						( ! account.charges_enabled ||
							! account.payouts_enabled ) && (
							<Notice.Root intent="warning">
								<Notice.Description>
									{ createInterpolateElement(
										__(
											'Payments or payouts may be disabled until missing business information is updated. <link>Update now</link>',
											'woocommerce-gateway-stripe'
										),
										{
											link: (
												<Link
													href="https://dashboard.stripe.com/account"
													openInNewTab
												/>
											),
										}
									) }
								</Notice.Description>
							</Notice.Root>
						) }
					<details className="wc-stripe-connection__details">
						<summary className="wc-stripe-connection__summary">
							{ __(
								'Account details',
								'woocommerce-gateway-stripe'
							) }
						</summary>
						<div className="wc-stripe-connection__account-details">
							<div className="wc-stripe-connection__account">
								<Stack
									direction="column"
									gap="xs"
									className="wc-stripe-connection__identity"
								>
									{ isLoading && (
										<Text variant="body-md">
											{ __(
												'Loading account details…',
												'woocommerce-gateway-stripe'
											) }
										</Text>
									) }
									{ ! isLoading && account.email && (
										<Text
											variant="heading-sm"
											render={ <p /> }
											className="wc-stripe-connection__email"
										>
											{ account.email }
										</Text>
									) }
									{ ! isLoading && account.id && (
										<Text
											variant="body-md"
											render={ <p /> }
										>
											{ account.id }
										</Text>
									) }
								</Stack>
								<ManageConnectionMenu
									onConfigure={ onConfigure }
									onRefresh={ onRefresh }
									onDisconnect={ () =>
										setIsDisconnectModalOpen( true )
									}
								/>
							</div>
							{ ! isLoading && hasAccount && (
								<>
									<ul className="wc-stripe-connection__statuses">
										<StatusItem
											label={ __(
												'Payments',
												'woocommerce-gateway-stripe'
											) }
											status={ getCapabilityStatus(
												account.charges_enabled
											) }
										/>
										<StatusItem
											label={ __(
												'Payouts',
												'woocommerce-gateway-stripe'
											) }
											status={ getCapabilityStatus(
												account.payouts_enabled
											) }
										/>
										<StatusItem
											label={ __(
												'Webhooks',
												'woocommerce-gateway-stripe'
											) }
											status={ webhookStatus }
										/>
										<StatusItem
											label={ __(
												'Sync',
												'woocommerce-gateway-stripe'
											) }
											status={ getSyncStatus(
												isPMCEnabled
											) }
										/>
									</ul>
									{ webhookStatus.intent !== 'none' &&
										data.webhook_status_message && (
											<Text
												variant="body-sm"
												className="wc-stripe-settings-next__muted"
											>
												{ data.webhook_status_message }
											</Text>
										) }
								</>
							) }
						</div>
					</details>
				</Stack>
			</CollapsibleCard.Content>
			{ keysModalMode && (
				<AccountKeysModal
					type={ keysModalMode }
					onClose={ () => setKeysModalMode( null ) }
				/>
			) }
			{ isDisconnectModalOpen && (
				<DisconnectStripeConfirmationModal
					onClose={ () => setIsDisconnectModalOpen( false ) }
					// The legacy page uses this to keep its account section mounted while the keys are
					// cleared; this page doesn't unmount on account reloads, and it reloads afterwards anyway.
					setKeepModalContent={ () => undefined }
				/>
			) }
		</CollapsibleCard.Root>
	);
};

export default StripeConnection;
