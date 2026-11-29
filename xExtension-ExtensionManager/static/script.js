document.querySelector('.extmgr').addEventListener('submit', function(e) {
	if (e.target.tagName === 'FORM') {
		var btn = e.submitter || e.target.querySelector('button[type="submit"]');
		if (btn) {
			btn.disabled = true;
			btn.textContent = '...';
		}
	}
});
