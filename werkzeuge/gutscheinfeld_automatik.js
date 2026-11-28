<script>
/* Gutscheinfeld: großschreiben, beim Verlassen automatisch einlösen, nie mit uneingelöstem Code absenden */
document.addEventListener('DOMContentLoaded', function () {
	var field = document.querySelector('form.frm-fluent-form input[name="payment-coupon"]');
	if (!field || !window.jQuery) return;
	var form = field.form;
	var redeem = field.parentNode.querySelector('.ff_input-group-text');
	var submit = form.querySelector('button[type="submit"]');
	var busy = false, submitAfter = false, skipBlur = false;

	function code() { return field.value.toUpperCase().replace(/\s+/g, ''); }
	function isApplied(c) {
		var hidden = form.querySelector('input[name="__ff_all_applied_coupons"]');
		return !!hidden && hidden.value.indexOf('"' + c + '"') !== -1;
	}
	function pending() { var c = code(); return c !== '' && !isApplied(c); }
	function apply() {
		if (busy || !pending()) return;
		field.value = code();
		redeem.click();
	}

	field.addEventListener('input', function () {
		var pos = field.selectionStart;
		field.value = code();
		field.setSelectionRange(pos, pos);
	});
	redeem.addEventListener('mousedown', function () { skipBlur = true; });
	redeem.addEventListener('click', function () {
		skipBlur = false;
		busy = pending();
		if (busy) setTimeout(function () { busy = false; }, 10000);
	});
	field.addEventListener('blur', function () {
		if (skipBlur) { skipBlur = false; return; }
		apply();
	});
	field.addEventListener('keydown', function (e) {
		if (e.key === 'Enter') { e.preventDefault(); apply(); }
	});
	submit.addEventListener('click', function (e) {
		if (!busy && !pending()) return;
		e.preventDefault();
		e.stopImmediatePropagation();
		submitAfter = true;
		apply();
	}, true);
	jQuery(document).ajaxComplete(function (e, xhr, settings) {
		if (String(settings.data).indexOf('fluentform_apply_coupon') === -1) return;
		busy = false;
		var go = submitAfter && xhr.status === 200;
		submitAfter = false;
		if (go) setTimeout(function () { submit.click(); }, 300);
	});
});
</script>
