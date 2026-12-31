/**
 * VRM vendor Select2 — searchable dropdown with inline vendor creation.
 */
(function ($, global) {
    'use strict';

    var defaults = {
        selectSelector: '#vendorSelect',
        modalSelector: '#assessment-dialog',
        searchUrl: '../vrm/actions/search_vendors.php',
        createUrl: '../vrm/actions/create_vendor.php',
        csrfToken: '',
        placeholder: 'Select or type vendor...',
        onChange: null,
        onCreated: null
    };

    var state = {
        initialized: false,
        creating: false,
        config: null
    };

    function notify(message, isError) {
        if (typeof global.toastr !== 'undefined') {
            if (isError) {
                global.toastr.error(message);
            } else {
                global.toastr.success(message);
            }
            return;
        }
        global.alert(message);
    }

    function $select() {
        return $(state.config.selectSelector);
    }

    function storeMeta(data) {
        if (!data || data.id == null) {
            return;
        }
        var $el = $select();
        var $opt = $el.find('option[value="' + data.id + '"]');
        if (!$opt.length) {
            $opt = $('<option/>').val(String(data.id)).text(data.text || data.name || '');
            $el.append($opt);
        }
        $opt.attr('data-criticality', data.criticality || '');
        $opt.attr('data-service-type', data.service_type || '');
    }

    function getSelectedMeta() {
        var $el = $select();
        var id = $el.val();
        if (!id) {
            return null;
        }
        var $opt = $el.find('option:selected');
        return {
            id: id,
            criticality: $opt.attr('data-criticality') || '',
            service_type: $opt.attr('data-service-type') || ''
        };
    }

    function setLoading(isLoading) {
        var $el = $select();
        $el.prop('disabled', isLoading);
        if (state.initialized) {
            $el.trigger('change.select2');
        }
    }

    function applySelection(vendor, triggerChange) {
        var $el = $select();
        storeMeta({
            id: vendor.id,
            text: vendor.name,
            criticality: vendor.criticality,
            service_type: vendor.service_type
        });
        var option = new Option(vendor.name, String(vendor.id), true, true);
        $(option).attr('data-criticality', vendor.criticality || '');
        $(option).attr('data-service-type', vendor.service_type || '');
        $el.append(option).val(String(vendor.id));
        if (state.initialized) {
            $el.trigger('change');
        }
        if (triggerChange !== false && typeof state.config.onChange === 'function') {
            state.config.onChange(getSelectedMeta());
        }
    }

    function createVendorInline(vendorName) {
        if (state.creating) {
            return;
        }
        state.creating = true;
        setLoading(true);

        $.ajax({
            url: state.config.createUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                name: vendorName,
                csrf_token: state.config.csrfToken
            }
        }).done(function (res) {
            if (!res || !res.success || !res.vendor) {
                notify((res && res.message) ? res.message : 'Create vendor failed', true);
                $select().val(null).trigger('change');
                return;
            }
            applySelection(res.vendor, true);
            notify(res.message || 'Vendor created successfully', false);
            if (typeof state.config.onCreated === 'function') {
                state.config.onCreated(res.vendor, !!res.existing);
            }
        }).fail(function () {
            notify('Create vendor failed', true);
            $select().val(null).trigger('change');
        }).always(function () {
            state.creating = false;
            setLoading(false);
        });
    }

    function initSelect2() {
        var $el = $select();
        if (!$el.length || state.initialized) {
            return;
        }

        var modalEl = $(state.config.modalSelector);
        $el.select2({
            width: '100%',
            placeholder: state.config.placeholder,
            allowClear: true,
            dropdownParent: modalEl.length ? modalEl : $(document.body),
            ajax: {
                url: state.config.searchUrl,
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return { q: params.term || '' };
                },
                processResults: function (data, params) {
                    var term = $.trim(params.term || '');
                    var items = (data && data.items) ? data.items.slice() : [];
                    if (term !== '') {
                        var exact = items.some(function (it) {
                            return (it.text || '').toLowerCase() === term.toLowerCase();
                        });
                        if (!exact) {
                            items.push({
                                id: 'new:' + term,
                                text: '\u2795 Create new vendor: "' + term + '"',
                                newTag: true
                            });
                        }
                    }
                    return { results: items };
                }
            },
            templateResult: function (item) {
                if (!item.id) {
                    return item.text;
                }
                if (item.newTag) {
                    return $('<span class="text-primary fw-semibold"></span>').text(item.text);
                }
                return item.text;
            }
        });

        $el.on('select2:select', function (e) {
            var data = e.params.data;
            if (data && data.newTag) {
                var vendorName = String(data.id).replace(/^new:/, '');
                createVendorInline(vendorName);
                return;
            }
            storeMeta(data);
            if (typeof state.config.onChange === 'function') {
                state.config.onChange(getSelectedMeta());
            }
        });

        $el.on('select2:clear', function () {
            if (typeof state.config.onChange === 'function') {
                state.config.onChange(null);
            }
        });

        state.initialized = true;
    }

    global.VrmVendorSelect = {
        init: function (config) {
            state.config = $.extend({}, defaults, config || {});
            initSelect2();
        },

        clear: function () {
            var $el = $select();
            $el.empty().val(null);
            if (state.initialized) {
                $el.trigger('change');
            }
        },

        setDisabled: function (disabled) {
            var $el = $select();
            $el.prop('disabled', !!disabled);
            if (state.initialized) {
                $el.trigger('change.select2');
            }
        },

        setVendorById: function (vendorId, done) {
            if (!vendorId) {
                if (typeof done === 'function') {
                    done();
                }
                return;
            }
            $.ajax({
                url: state.config.searchUrl,
                dataType: 'json',
                data: { id: vendorId }
            }).done(function (data) {
                if (data && data.items && data.items.length) {
                    applySelection({
                        id: data.items[0].id,
                        name: data.items[0].text,
                        criticality: data.items[0].criticality,
                        service_type: data.items[0].service_type
                    }, false);
                }
                if (typeof done === 'function') {
                    done();
                }
            }).fail(function () {
                if (typeof done === 'function') {
                    done();
                }
            });
        },

        getSelectedMeta: getSelectedMeta
    };
})(jQuery, window);
