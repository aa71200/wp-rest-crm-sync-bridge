import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import { createElement, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const path = '/crm-sync/v1/settings';

function toForm(data) {
	return {
		...data,
		allowed_hosts: data.allowed_hosts.join('\n'),
		webhook_secret: '',
		api_token: '',
		clear_webhook_secret: false,
		clear_api_token: false,
	};
}

export default function Settings() {
	const [form, setForm] = useState(null);
	const [loading, setLoading] = useState(true);
	const [saving, setSaving] = useState(false);
	const [notice, setNotice] = useState(null);
	const [refresh, setRefresh] = useState(0);

	useEffect(() => {
		const controller = new AbortController();
		let active = true;
		setLoading(true);
		setNotice(null);
		apiFetch({ path, signal: controller.signal })
			.then((data) => {
				if (active) setForm(toForm(data));
			})
			.catch((error) => {
				if (active) setNotice({ status: 'error', text: error.message || __('Could not load settings.', 'wp-rest-crm-sync-bridge') });
			})
			.finally(() => {
				if (active) setLoading(false);
			});
		return () => {
			active = false;
			controller.abort();
		};
	}, [refresh]);

	function change(field, value) {
		setForm((previous) => ({ ...previous, [field]: value }));
	}

	async function save(event) {
		event.preventDefault();
		setSaving(true);
		setNotice(null);
		const data = {
			allowed_hosts: form.allowed_hosts.split(/[\n,]/).map((host) => host.trim()).filter(Boolean),
			replay_window: Number(form.replay_window),
			retention_days: Number(form.retention_days),
			delete_on_uninstall: form.delete_on_uninstall,
			auto_sync_on_update: Boolean(form.auto_sync_on_update),
		};
		if (!form.endpoint_locked) data.endpoint = form.endpoint;
		if (form.clear_webhook_secret) {
			data.clear_webhook_secret = true;
		} else if (form.webhook_secret) {
			data.webhook_secret = form.webhook_secret;
		}
		if (form.clear_api_token) {
			data.clear_api_token = true;
		} else if (form.api_token) {
			data.api_token = form.api_token;
		}
		try {
			const response = await apiFetch({ path, method: 'POST', data });
			setForm(toForm(response));
			setNotice({ status: 'success', text: __('Settings saved.', 'wp-rest-crm-sync-bridge') });
		} catch (error) {
			setNotice({ status: 'error', text: error.message || __('Could not save settings.', 'wp-rest-crm-sync-bridge') });
		} finally {
			setSaving(false);
		}
	}

	function credential(field, label, clearLabel, keepLabel) {
		const { configured, locked } = form.credentials[field];
		const clearKey = 'clear_' + field;
		const clearing = Boolean(form[clearKey]);
		let help = configured
			? __('Configured. Leave empty to keep the current value.', 'wp-rest-crm-sync-bridge')
			: __('A value has not been configured.', 'wp-rest-crm-sync-bridge');
		if (clearing) help = __('Will be removed when you save settings.', 'wp-rest-crm-sync-bridge');
		if (locked) help = __('Managed in wp-config.php.', 'wp-rest-crm-sync-bridge');

		return <div className="wprb-credential">
			<TextControl label={label} help={help} type="password" autoComplete="new-password"
				disabled={locked || saving || clearing} value={clearing ? '' : form[field]} onChange={(value) => change(field, value)} />
			{configured && !locked && <Button variant="secondary" disabled={saving}
				onClick={() => setForm((previous) => ({ ...previous, [clearKey]: !clearing, [field]: !clearing ? '' : previous[field] }))}>
				{clearing ? keepLabel : clearLabel}
			</Button>}
		</div>;
	}

	return (
		<section className="wprb-section wprb-settings">
			{notice && <Notice status={notice.status} isDismissible={false}>{notice.text}</Notice>}
			{loading && <Spinner />}
			{!loading && !form && <Button variant="secondary" onClick={() => setRefresh(refresh + 1)}>
				{__('Reload settings', 'wp-rest-crm-sync-bridge')}
			</Button>}
			{form && !loading && <form onSubmit={save} aria-busy={saving}>
				{form.endpoint_invalid && <Notice status="warning" isDismissible={false}>
					{__('The previous endpoint must be replaced with an HTTPS URL on port 443.', 'wp-rest-crm-sync-bridge')}
				</Notice>}
				<fieldset disabled={saving}>
					<TextControl label={__('CRM endpoint URL', 'wp-rest-crm-sync-bridge')} type="url" value={form.endpoint}
						disabled={form.endpoint_locked} onChange={(value) => change('endpoint', value)}
						help={form.endpoint_locked ? __('Managed in wp-config.php.', 'wp-rest-crm-sync-bridge') : undefined} />
					<TextareaControl label={__('Allowed outbound hostnames', 'wp-rest-crm-sync-bridge')} value={form.allowed_hosts}
						help={__('Use exact hostnames, one per line.', 'wp-rest-crm-sync-bridge')}
						onChange={(value) => change('allowed_hosts', value)} />
					{credential('webhook_secret', __('New webhook secret', 'wp-rest-crm-sync-bridge'), __('Clear webhook secret', 'wp-rest-crm-sync-bridge'), __('Keep webhook secret', 'wp-rest-crm-sync-bridge'))}
					{credential('api_token', __('New CRM API token', 'wp-rest-crm-sync-bridge'), __('Clear CRM API token', 'wp-rest-crm-sync-bridge'), __('Keep CRM API token', 'wp-rest-crm-sync-bridge'))}
					<div className="wprb-filters">
						<TextControl label={__('Replay window (seconds)', 'wp-rest-crm-sync-bridge')} type="number"
							min="60" max="3600" required value={String(form.replay_window)}
							onChange={(value) => change('replay_window', value)} />
						<TextControl label={__('Log retention (days)', 'wp-rest-crm-sync-bridge')} type="number"
							min="1" max="365" required value={String(form.retention_days)}
							onChange={(value) => change('retention_days', value)} />
					</div>
					<ToggleControl label={__('Auto-sync on user profile update', 'wp-rest-crm-sync-bridge')}
						checked={Boolean(form.auto_sync_on_update)} onChange={(value) => change('auto_sync_on_update', value)} />
					<ToggleControl label={__('Delete the event table on uninstall', 'wp-rest-crm-sync-bridge')}
						checked={form.delete_on_uninstall} onChange={(value) => change('delete_on_uninstall', value)} />
					<Button variant="primary" type="submit" isBusy={saving}>{__('Save settings', 'wp-rest-crm-sync-bridge')}</Button>
				</fieldset>
			</form>}
		</section>
	);
}
