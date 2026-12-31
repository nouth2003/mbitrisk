
function init_default_editor(selector) {

	tinymce.init({
		// Agreeing to the open source license terms
		license_key: 'gpl',

	    selector: selector,
	    statusbar: false,
	    // Tip! To make TinyMCE leaner, only include the plugins you actually need.
        plugins: 'searchreplace directionality visualblocks visualchars image link table charmap advlist lists help charmap quickbars',

        menubar: 'file edit view insert format tools table help',

	    // We have put our custom insert token button last.
        toolbar: 'undo redo | bold italic underline strikethrough | fontselect fontsizeselect formatselect | alignleft aligncenter alignright alignjustify | outdent indent |  numlist bullist | forecolor backcolor removeformat | hr charmap image link | ltr rtl',
        toolbar_mode: 'wrap',
        quickbars_insert_toolbar: false,
        contextmenu: 'link image table',
        height: 600,

  		color_default_background: '#FBEEB8', // Set the default background color to light yellow
  		color_default_foreground: '#E03E2D', // Set the default text color to red

        branding: false,  // Remove the "Powered by Tiny"
        elementpath: false,  // Stop showing the selected element TAG
        promotion: false, // Don't display the 'Upgrade' button

        // Need to set the URL options to prevent converting urls to relative urls that would make it not work in emails and such
        relative_urls : false,
        remove_script_host : false,
        convert_urls : true,

		// Turn off the option to allow selection of the target of the link, in the code it'll be set to _blank anyway.
		link_target_list: false,

	});
}

// init editor for modal; options.height overrides default editor height (px)
// options.autoresize: grow/shrink to content (uses TinyMCE autoresize plugin + min_height)
function init_minimun_editor(selector, options) {

    options = options || {};
    var editorHeight = (typeof options.height === 'number' && options.height > 0) ? options.height : 250;
    var useAutoresize = !!options.autoresize;
    var plugins = 'searchreplace directionality visualblocks visualchars image link table charmap advlist lists help charmap quickbars';
    if (useAutoresize) {
        plugins += ' autoresize';
    }

    var tinymceConfig = {
		// Agreeing to the open source license terms
		license_key: 'gpl',

        selector: selector,
        statusbar: false,
        // Tip! To make TinyMCE leaner, only include the plugins you actually need.
        plugins: plugins,

        menubar: false,
        toolbar: 'undo redo bold italic underline forecolor backcolor link align bullist numlist',
        toolbar_mode: 'wrap',
        quickbars_insert_toolbar: false,
        contextmenu: 'link image table',

  		color_default_background: '#FBEEB8', // Set the default background color to light yellow
  		color_default_foreground: '#E03E2D', // Set the default text color to red

        // Need to set the URL options to prevent converting urls to relative urls that would make it not work in emails and such
        relative_urls : false,
        remove_script_host : false,
        convert_urls : true,

		// Turn off the option to allow selection of the target of the link, in the code it'll be set to _blank anyway.
		link_target_list: false,

        setup: function (editor) {
            editor.on('change', function () {
                editor.save();
            });
        }
    };

    if (useAutoresize) {
        // Fixed height fights autoresize; min_height is the floor for empty/short content.
        tinymceConfig.min_height = editorHeight;
        // Ensure autoresize can grow without a hard cap unless caller sets one.
        tinymceConfig.max_height = (typeof options.max_height === 'number' && options.max_height > 0)
            ? options.max_height
            : 0;
        tinymceConfig.setup = function (editor) {
            editor.on('change', function () {
                editor.save();
            });
            // Re-measure after first paint / content load so long initial HTML expands.
            editor.on('init', function () {
                setTimeout(function () {
                    try {
                        editor.execCommand('mceAutoResize');
                    } catch (e) { /* plugin optional */ }
                }, 0);
            });
            editor.on('SetContent input NodeChange keyup', function () {
                try {
                    editor.execCommand('mceAutoResize');
                } catch (e) { /* ignore */ }
            });
        };
    } else {
        tinymceConfig.height = editorHeight;
    }

    if (options.content_style) {
        tinymceConfig.content_style = options.content_style;
    }

    tinymce.init(tinymceConfig);
}
// Bootstrap modal integration for Bootstrap 4 or below
$(document).on('focusin', function(e) {
  if ($(e.target).closest(".tox-tinymce, .tox-tinymce-aux, .moxman-window, .tam-assetmanager-root").length) {
    e.stopImmediatePropagation();
  }
});
