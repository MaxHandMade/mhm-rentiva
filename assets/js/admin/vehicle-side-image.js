/**
 * The "Side view" box of the vehicle edit screen: one picture from the media library.
 */
(function () {
	'use strict';

	document.querySelectorAll('.mhm-side-image').forEach(function (box) {
		const field = box.querySelector('input[type="hidden"]');
		const chosen = box.querySelector('.mhm-side-image-chosen');
		const empty = box.querySelector('.mhm-side-image-empty');
		const change = box.querySelector('.mhm-side-image-change');
		const set = box.querySelector('.mhm-side-image-set');
		const picture = change.querySelector('img');
		let frame;

		function show(id, url) {
			field.value = id;
			picture.src = url;
			chosen.hidden = !id;
			empty.hidden = !!id;
			const mark = box.querySelector('.mhm-thumbnail-hidden');
			if (id && mark) {
				mark.remove();
			}
		}

		function open() {
			if (!frame) {
				frame = window.wp.media({
					title: box.dataset.title,
					button: { text: box.dataset.button },
					library: { type: 'image' },
					multiple: false,
				});
				frame.on('open', function () {
					const current = field.value ? window.wp.media.attachment(field.value) : null;
					if (current) {
						current.fetch();
					}
					frame.state().get('selection').reset(current ? [current] : []);
				});
				frame.on('select', function () {
					const image = frame.state().get('selection').first().toJSON();
					show(String(image.id), image.sizes && image.sizes.medium ? image.sizes.medium.url : image.url);
				});
				// The button that opened the window may be hidden by now.
				frame.on('close', function () {
					setTimeout(function () {
						(field.value ? change : set).focus();
					});
				});
			}
			frame.open();
		}

		set.addEventListener('click', open);
		change.addEventListener('click', open);
		box.querySelector('.mhm-side-image-remove').addEventListener('click', function () {
			show('', '');
			set.focus();
		});
	});
})();
