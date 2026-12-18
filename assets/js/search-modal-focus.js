document.addEventListener('DOMContentLoaded', () => {
	// WordPress can print footer scripts before it renders the modal.
	const modal = document.querySelector('search-modal-snippet');
	if (!modal) {
		return;
	}

	let previousFocus;
	modal.addEventListener('open', () => {
		// The hosted snippet emits open before it focuses its search field.
		// Keep the actual control when the shortcut starts inside a shadow root.
		previousFocus = document.activeElement;
		while (previousFocus?.shadowRoot?.activeElement) {
			previousFocus = previousFocus.shadowRoot.activeElement;
		}
	});

	modal.addEventListener('close', () => {
		if (previousFocus?.isConnected && previousFocus !== document.body) {
			previousFocus.focus({ preventScroll: true });
		}
		previousFocus = null;
	});
});
