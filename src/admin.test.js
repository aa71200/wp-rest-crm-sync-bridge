import apiFetch from '@wordpress/api-fetch';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import EventLog from './event-log';
import Settings from './settings';
import UserSync from './user-sync';

jest.mock('@wordpress/api-fetch', () => jest.fn());

const saved = {
	endpoint: 'https://crm.example.test/v1',
	endpoint_locked: false,
	endpoint_invalid: false,
	allowed_hosts: ['crm.example.test'],
	replay_window: 300,
	retention_days: 30,
	delete_on_uninstall: false,
	auto_sync_on_update: false,
	credentials: {
		webhook_secret: { configured: true, locked: false },
		api_token: { configured: true, locked: false },
	},
};

const failed = {
	id: 18, event_id: 'outbound-fixture', user_id: 5, endpoint_or_source: 'crm.example.test',
	direction: 'outbound', status: 'failed', attempts: 1, http_status: 502,
	error_message: 'The CRM did not accept the request.', updated_at: '2026-12-01 12:00:00', retryable: true,
};

function page(items = []) {
	return { items, pagination: { total_pages: items.length ? 1 : 0 } };
}

beforeEach(() => apiFetch.mockReset());

test('settings go through the admin route and clear write-only fields after saving', async () => {
	apiFetch.mockResolvedValueOnce(saved).mockResolvedValueOnce({ ...saved, retention_days: 14 });
	const { container } = render(<Settings />);
	const secret = await screen.findByLabelText(/New webhook secret/);
	expect(secret.value).toBe('');
	fireEvent.change(secret, { target: { value: 'fake-new-webhook-secret-for-tests' } });
	fireEvent.change(screen.getByLabelText('Log retention (days)'), { target: { value: '14' } });
	fireEvent.click(screen.getByRole('button', { name: 'Save settings' }));
	await within(container).findByText('Settings saved.');
	expect(apiFetch).toHaveBeenLastCalledWith({
		path: '/crm-sync/v1/settings', method: 'POST',
		data: {
			endpoint: saved.endpoint, allowed_hosts: saved.allowed_hosts, retention_days: 14, replay_window: 300,
			delete_on_uninstall: false, auto_sync_on_update: false, webhook_secret: 'fake-new-webhook-secret-for-tests',
		},
	});
	expect(screen.getByLabelText(/New webhook secret/).value).toBe('');
	expect(screen.getByLabelText(/New CRM API token/).value).toBe('');
});

test('changing direction and status updates the log query and resets pagination', async () => {
	apiFetch.mockResolvedValueOnce({ ...page([failed]), pagination: { total_pages: 2 } })
		.mockResolvedValueOnce({ ...page([failed]), pagination: { total_pages: 2 } })
		.mockResolvedValueOnce(page([failed])).mockResolvedValueOnce(page([failed]));
	render(<EventLog />);
	await screen.findByText('outbound-fixture');
	fireEvent.click(screen.getByRole('button', { name: 'Next' }));
	await waitFor(() => expect(apiFetch.mock.calls[1][0].path).toContain('page=2'));
	fireEvent.change(screen.getByLabelText('Direction'), { target: { value: 'outbound' } });
	await waitFor(() => expect(apiFetch.mock.calls[2][0].path).toContain('direction=outbound'));
	expect(apiFetch.mock.calls[2][0].path).toContain('page=1');
	fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'failed' } });
	await waitFor(() => expect(apiFetch.mock.calls[3][0].path).toContain('status=failed'));
});

test('a failed outbound row retries once and the log refreshes', async () => {
	apiFetch.mockResolvedValueOnce(page([failed])).mockResolvedValueOnce({ synced: true })
		.mockResolvedValueOnce(page([{ ...failed, status: 'processed', retryable: false, attempts: 2 }]));
	render(<EventLog />);
	fireEvent.click(await screen.findByRole('button', { name: 'Retry' }));
	expect(apiFetch).toHaveBeenNthCalledWith(2, {
		path: '/crm-sync/v1/events/18/retry', method: 'POST',
	});
	await screen.findByText('The contact was sent.');
	await waitFor(() => expect(screen.queryByRole('button', { name: 'Retry' })).toBeNull());
});

test('the log surfaces an API error and can recover through Refresh', async () => {
	apiFetch.mockRejectedValueOnce(new Error('Event store unavailable')).mockResolvedValueOnce(page());
	const { container } = render(<EventLog />);
	await within(container).findByText('Event store unavailable');
	fireEvent.click(screen.getByRole('button', { name: 'Refresh' }));
	await screen.findByText('No events match these filters.');
	expect(within(container).queryByText('Event store unavailable')).toBeNull();
});

test('manual search selects a WordPress user and shows the result of a send', async () => {
	apiFetch.mockResolvedValueOnce([{ id: 42, display_name: 'Northline Contact', login: 'northline' }])
		.mockResolvedValueOnce({ upstream_code: 204 });
	const { container } = render(<UserSync />);
	fireEvent.change(screen.getByLabelText('Find a WordPress user'), { target: { value: 'Northline' } });
	fireEvent.click(screen.getByRole('button', { name: 'Search users' }));
	fireEvent.change(await screen.findByLabelText('User to sync'), { target: { value: '42' } });
	fireEvent.click(screen.getByRole('button', { name: 'Sync selected user' }));
	await within(container).findByText('Contact sent. The CRM returned HTTP 204.');
	expect(apiFetch).toHaveBeenLastCalledWith({ path: '/crm-sync/v1/sync/user/42', method: 'POST' });
});

test('settings support clearing stored secrets and toggling auto-sync', async () => {
	const cleared = {
		...saved,
		auto_sync_on_update: true,
		credentials: { webhook_secret: { configured: false, locked: false }, api_token: { configured: true, locked: false } },
	};
	apiFetch.mockResolvedValueOnce(saved).mockResolvedValueOnce(cleared);
	const { container } = render(<Settings />);
	fireEvent.click(await screen.findByRole('button', { name: 'Clear webhook secret' }));
	fireEvent.click(screen.getByLabelText('Auto-sync on user profile update'));
	fireEvent.click(screen.getByRole('button', { name: 'Save settings' }));
	await within(container).findByText('Settings saved.');
	expect(apiFetch).toHaveBeenLastCalledWith({
		path: '/crm-sync/v1/settings', method: 'POST',
		data: {
			endpoint: saved.endpoint, allowed_hosts: saved.allowed_hosts, retention_days: 30, replay_window: 300,
			delete_on_uninstall: false, auto_sync_on_update: true, clear_webhook_secret: true,
		},
	});
});
