import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, SelectControl, Spinner } from '@wordpress/components';
import { createElement, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const endpoint = '/crm-sync/v1/events';
const directions = {
	inbound: __('Inbound', 'wp-rest-crm-sync-bridge'),
	outbound: __('Outbound', 'wp-rest-crm-sync-bridge'),
};
const statuses = {
	processed: __('Processed', 'wp-rest-crm-sync-bridge'),
	failed: __('Failed', 'wp-rest-crm-sync-bridge'),
	retrying: __('Retrying', 'wp-rest-crm-sync-bridge'),
};

function options(labels) {
	return [
		{ value: '', label: __('All', 'wp-rest-crm-sync-bridge') },
		...Object.entries(labels).map(([value, label]) => ({ value, label })),
	];
}

export default function EventLog() {
	const [query, setQuery] = useState({ direction: '', status: '', page: 1 });
	const [result, setResult] = useState(null);
	const [refresh, setRefresh] = useState(0);
	const [loading, setLoading] = useState(true);
	const [error, setError] = useState('');
	const [retrying, setRetrying] = useState(0);
	const [feedback, setFeedback] = useState('');

	useEffect(() => {
		const controller = new AbortController();
		let active = true;
		const params = new URLSearchParams(query);
		setLoading(true);
		setError('');
		apiFetch({ path: endpoint + '?' + params, signal: controller.signal })
			.then((data) => {
				if (active) setResult(data);
			})
			.catch((failure) => {
				if (active) setError(failure.message || __('Could not load events.', 'wp-rest-crm-sync-bridge'));
			})
			.finally(() => {
				if (active) setLoading(false);
			});
		return () => {
			active = false;
			controller.abort();
		};
	}, [query, refresh]);

	async function retry(id) {
		setRetrying(id);
		setFeedback('');
		try {
			await apiFetch({ path: endpoint + '/' + id + '/retry', method: 'POST' });
			setFeedback(__('The contact was sent.', 'wp-rest-crm-sync-bridge'));
		} catch (failure) {
			setFeedback(failure.message || __('The retry failed.', 'wp-rest-crm-sync-bridge'));
		} finally {
			setRetrying(0);
			setRefresh((previous) => previous + 1);
		}
	}

	function filter(field, value) {
		setQuery((previous) => ({ ...previous, [field]: value, page: 1 }));
	}

	const events = result?.items ?? [];
	const pages = result?.pagination.total_pages ?? 0;

	return (
		<section className="wprb-section">
			<div className="wprb-filters">
				<SelectControl label={__('Direction', 'wp-rest-crm-sync-bridge')} value={query.direction}
					options={options(directions)} onChange={(value) => filter('direction', value)} />
				<SelectControl label={__('Status', 'wp-rest-crm-sync-bridge')} value={query.status}
					options={options(statuses)} onChange={(value) => filter('status', value)} />
				<Button variant="secondary" disabled={loading} onClick={() => setRefresh(refresh + 1)}>
					{__('Refresh', 'wp-rest-crm-sync-bridge')}
				</Button>
			</div>
			<div role="status" aria-live="polite">{feedback}</div>
			{error && <Notice status="error" isDismissible={false}>{error}</Notice>}
			<div className="wprb-table-frame" aria-busy={loading}>
				{loading && <Spinner />}
				{!loading && !error && events.length === 0 && (
					<p>{__('No events match these filters.', 'wp-rest-crm-sync-bridge')}</p>
				)}
				{events.length > 0 && (
					<table className="widefat striped">
						<caption className="screen-reader-text">{__('CRM sync events', 'wp-rest-crm-sync-bridge')}</caption>
						<thead><tr>
							<th scope="col">{__('Event and source', 'wp-rest-crm-sync-bridge')}</th>
							<th scope="col">{__('Status', 'wp-rest-crm-sync-bridge')}</th>
							<th scope="col">{__('User', 'wp-rest-crm-sync-bridge')}</th>
							<th scope="col">{__('Attempts / HTTP', 'wp-rest-crm-sync-bridge')}</th>
							<th scope="col">{__('Updated (UTC)', 'wp-rest-crm-sync-bridge')}</th>
							<th scope="col">{__('Action', 'wp-rest-crm-sync-bridge')}</th>
						</tr></thead>
						<tbody>{events.map((event) => (
							<tr key={event.id}>
								<td><code>{event.event_id}</code><br />{directions[event.direction]} · {event.endpoint_or_source || '—'}</td>
								<td><strong>{statuses[event.status]}</strong>
									{event.error_message && <div>{event.error_message}</div>}
								</td>
								<td>{event.user_id || '—'}</td>
								<td>{event.attempts} / {event.http_status ?? '—'}</td>
								<td>{event.updated_at}</td>
								<td>{event.retryable && (
									<Button variant="secondary" disabled={retrying !== 0 || loading}
										isBusy={retrying === event.id} onClick={() => retry(event.id)}>
										{__('Retry', 'wp-rest-crm-sync-bridge')}
									</Button>
								)}</td>
							</tr>
						))}</tbody>
					</table>
				)}
			</div>
			{(pages > 1 || query.page > 1) && (
				<nav className="wprb-pagination" aria-label={__('Event pages', 'wp-rest-crm-sync-bridge')}>
					<Button variant="secondary" disabled={loading || query.page <= 1}
						onClick={() => setQuery({ ...query, page: query.page - 1 })}>
						{__('Previous', 'wp-rest-crm-sync-bridge')}
					</Button>
					<span>{sprintf(
						/* translators: 1: Current page. 2: Total pages. */
						__('Page %1$d of %2$d', 'wp-rest-crm-sync-bridge'), query.page, pages
					)}</span>
					<Button variant="secondary" disabled={loading || query.page >= pages}
						onClick={() => setQuery({ ...query, page: query.page + 1 })}>
						{__('Next', 'wp-rest-crm-sync-bridge')}
					</Button>
				</nav>
			)}
		</section>
	);
}
