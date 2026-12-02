import { createElement, createRoot } from '@wordpress/element';
import App from './app';
import './index.css';

const root = document.getElementById('wprb-admin');
if (root) {
	createRoot(root).render(<App />);
}
