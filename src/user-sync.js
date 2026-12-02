import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, SelectControl, TextControl } from '@wordpress/components';
import { createElement, Fragment, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

export default function UserSync() {
	const [search, setSearch] = useState('');
	const [users, setUsers] = useState(null);
	const [selected, setSelected] = useState('');
	const [searching, setSearching] = useState(false);
	const [sending, setSending] = useState(false);
	const [notice, setNotice] = useState(null);
	const request = useRef(null);

	useEffect(() => () => request.current?.abort(), []);

	async function findUser(event) {
		event.preventDefault();
		const term = search.trim();
		if (term.length < 2) return;
		request.current?.abort();
		const controller = new AbortController();
		request.current = controller;
		setSearching(true);
		setSelected('');
		setUsers(null);
		setNotice(null);
		try {
			const result = await apiFetch({
				path: '/crm-sync/v1/users?' + new URLSearchParams({ search: term }),
				signal: controller.signal,
			});
			if (!controller.signal.aborted) setUsers(result);
		} catch (error) {
			if (!controller.signal.aborted) {
				setNotice({ status: 'error', text: error.message || __('Could not search users.', 'wp-rest-crm-sync-bridge') });
			}
		} finally {
			if (!controller.signal.aborted) setSearching(false);
		}
	}

	async function sync() {
		setSending(true);
		setNotice(null);
		try {
			const result = await apiFetch({ path: '/codexawp-crm/v1/sync/user/' + selected, method: 'POST' });
			setNotice({ status: 'success', text: sprintf(
				/* translators: %d: CRM HTTP status code. */
				__('Contact sent. The CRM returned HTTP %d.', 'wp-rest-crm-sync-bridge'), result.upstream_code
			) });
		} catch (error) {
			setNotice({ status: 'error', text: error.message || __('Could not send this contact.', 'wp-rest-crm-sync-bridge') });
		} finally {
			setSending(false);
		}
	}

	return (
		<section className="wprb-section wprb-settings">
			<div aria-live="polite">
				{notice && <Notice status={notice.status} isDismissible={false}>{notice.text}</Notice>}
			</div>
			<form className="wprb-filters" onSubmit={findUser} aria-busy={searching}>
				<TextControl label={__('Find a WordPress user', 'wp-rest-crm-sync-bridge')} type="search" value={search}
					onChange={setSearch} maxLength={80} disabled={sending} />
				<Button variant="secondary" type="submit" disabled={search.trim().length < 2 || sending || searching} isBusy={searching}>
					{__('Search users', 'wp-rest-crm-sync-bridge')}
				</Button>
			</form>
			{users?.length === 0 && <p role="status">{__('No matching users found.', 'wp-rest-crm-sync-bridge')}</p>}
			{users?.length > 0 && <>
				<SelectControl label={__('User to sync', 'wp-rest-crm-sync-bridge')} value={selected} onChange={setSelected}
					disabled={sending} options={[
						{ value: '', label: __('Select a user', 'wp-rest-crm-sync-bridge') },
						...users.map((user) => ({ value: String(user.id), label: user.display_name + ' (' + user.login + ')' })),
					]} />
				<Button variant="primary" disabled={!selected || sending} isBusy={sending} onClick={sync}>
					{__('Sync selected user', 'wp-rest-crm-sync-bridge')}
				</Button>
			</>}
		</section>
	);
}
