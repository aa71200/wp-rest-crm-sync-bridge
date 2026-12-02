import { TabPanel } from '@wordpress/components';
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import EventLog from './event-log';
import UserSync from './user-sync';
import Settings from './settings';

export default function App() {
	const tabs = [
		{ name: 'events', title: __('Sync Log & Queue', 'wp-rest-crm-sync-bridge') },
		{ name: 'users', title: __('Manual User Sync', 'wp-rest-crm-sync-bridge') },
		{ name: 'settings', title: __('Connection & Security', 'wp-rest-crm-sync-bridge') },
	];
	const views = { events: EventLog, users: UserSync, settings: Settings };

	return (
		<TabPanel className="wprb-panel" tabs={tabs}>
			{({ name }) => {
				const View = views[name];
				return <View key={name} />;
			}}
		</TabPanel>
	);
}
