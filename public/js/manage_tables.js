(function(dialog_support, $) {

    let btn_id, dialog_ref;

    const hide = function() {
        dialog_ref && dialog_ref.close();
    };

    const clicked_id = function() {
        return btn_id;
    };

    const submit = function(button_id) {
        return function(dlog_ref) {
            const form = $('form', dlog_ref.$modalBody).first();
            const validator = form.data('validator');
            const submitted = validator && validator.formSubmitted;

            btn_id = button_id;
            dialog_ref = dlog_ref;

            if (button_id == 'submit' && (!submitted && btn_id != "btnNew")) {
                form.submit();
                validator.valid() && $('#submit').prop('disabled', true).css('opacity', 0.5);
            }
            return false;
        }
    };

    const button_class = {
        'submit' : 'btn-primary',
        'delete' : 'btn-danger'
    };

    const init = function(selector) {

        const buttons = function(event) {
            const buttons = [];
            let dialog_class = 'modal-dlg';
            $.each($(this).attr('class').split(/\s+/), function(classIndex, className) {
                const width_class = className.split("modal-dlg-");
                if (width_class && width_class.length > 1) {
                    dialog_class = className;
                }
            });

            const has_new_btn = "btnNew" in $(this).data();
            $.each($(this).data(), function(name, value) {
                const btn_class = name.split("btn");
                if (btn_class && btn_class.length > 1) {
                    const btn_name = btn_class[1].toLowerCase();
                    const is_submit = btn_name == 'submit';
                    const is_new = btn_name === 'new';
                    const is_enter = has_new_btn ? is_new: is_submit;
                    buttons.push({
                        id: btn_name,
                        label: value,
                        cssClass: button_class[btn_name],
                        hotkey: is_enter ? 13 : undefined, // Enter
                        action: submit(btn_name)
                    });
                }
            });

            !buttons.length && buttons.push({
                id: 'close',
                label: lang.line('common_close'),
                cssClass: 'btn-primary',
                action: function(dialog_ref) {
                    dialog_ref.close();
                }
            });
            return { buttons: buttons.sort(function(a, b) {
                return ($(b).text()) < ($(a).text()) ? -1 : 1;
            }), cssClass: dialog_class};
        };

        const add_content_buttons = function(dialog_ref, $content) {
            $content.find('[data-dialog-button]').each(function() {
                const $marker = $(this);
                const id = $marker.attr('id');

                dialog_ref.getButtons().unshift({
                    id: id,
                    label: $marker.data('label'),
                    cssClass: $marker.data('css-class') || 'btn-default',
                    action: function() {
                        $content.trigger('dialog-button:click', [id]);
                        return false;
                    }
                });

                $marker.remove();
            });

            dialog_ref.updateButtons();
        };

        $(selector).each(function(index, $element) {

            return $(selector).off('click').on('click', function(event) {
                let $link = $(event.target);
                $link = !$link.is("a, button") ? $link.parents("a, button") : $link ;
                let dialog_ref;
                dialog_ref = BootstrapDialog.show($.extend({
                    title: $link.attr('title'),
                    message: (function() {
                        const node = $('<div></div>');
                        $.get($link.attr('href') || $link.data('href'), function(data) {
                            node.html(data);
                            add_content_buttons(dialog_ref, node);
                        });
                        return node;
                    })
                }, buttons.call(this, event)));

                return false;
            });
        });
    };

    $.extend(dialog_support, {
        init: init,
        submit: submit,
        hide: hide,
        clicked_id: clicked_id
    });

})(window.dialog_support = window.dialog_support || {}, jQuery);

(function(table_support, $) {

    let enable_actions = function(callback) {
        return function() {
            const selection_empty = selected_rows().length == 0;
            $("#toolbar button:not(.dropdown-toggle)").attr('disabled', selection_empty);
            typeof callback == 'function' && callback();
        }
    };

    const table = function() {
        return $("#table").data('bootstrap.table');
    }

    const selected_ids = function () {
        return $.map(table().getSelections(), function (element) {
            return element[options.uniqueId || 'id'] !== '-' ? element[options.uniqueId || 'id'] : null;
        });
    };

    const selected_rows = function () {
        return $("#table td input:checkbox:checked").parents("tr");
    };

    const row_selector = function(id) {
        return "tr[data-uniqueid='" + id + "']";
    };

    const rows_selector = function(ids) {
        const selectors = [];
        ids = ids instanceof Array ? ids : ("" + ids).split(":");
        $.each(ids, function(index, element) {
            selectors.push(row_selector(element));
        });
        return selectors;;
    };

    const highlight_row = function (id, color) {
        $(rows_selector(id)).each(function(index, element) {
            const original = $(element).css('backgroundColor');
            $(element).find("td").animate({backgroundColor: color || '#e1ffdd'}, "slow", "linear")
                .animate({backgroundColor: color || '#e1ffdd'}, 5000)
                .animate({backgroundColor: original}, "slow", "linear");
        });
    };

    const do_action = function(action) {
        return function (url, ids) {
            if (confirm($.fn.bootstrapTable.defaults.formatConfirmAction(action))) {
                const affectedIds = ids || selected_ids();
                const finishDelete = action === 'delete' && options ? trackDelete() : $.noop;
                $.post((url || options.resource) + '/' + action, {'ids[]': affectedIds}, function (response) {
                    // Delete was successful, remove checkbox rows
                    if (response.success) {
                        if (options) {
                            const selector = ids ? row_selector(ids) : selected_rows();
                            table().collapseAllRows();
                            if (action === 'delete') {
                                // Runs when the animation ends, also if another page or delete replaced the rows meanwhile
                                setTimeout(function () {
                                    removeRowsAndBackfill(affectedIds, finishDelete);
                                }, 1200);
                            }
                            $(selector).each(function (index, element) {
                                $(this).find("td").animate({backgroundColor: "green"}, 1200, "linear")
                                    .end().animate({opacity: 0}, 1200, "linear", function () {
                                    if (action === 'delete') {
                                        return;
                                    }
                                    table().remove({
                                        field: options.uniqueId,
                                        values: selected_ids()
                                    });
                                    if (index == $(selector).length - 1) {
                                        refresh();
                                        enable_actions();
                                    }
                                });
                            });
                        } else {
                            location.reload();
                        }
                        $.notify(response.message, {type: 'success'});
                    } else {
                        finishDelete();
                        $.notify(response.message, {type: 'danger'});
                    }
                }, "json").fail(finishDelete);
            } else {
                return false;
            }
        };
    };

    let load_success = function(callback) {
        return function(response) {
            typeof options.load_callback == 'function' && options.load_callback();
            options.load_callback = undefined;
            dialog_support.init("a.modal-dlg");
            typeof callback == 'function' && callback.call(this, response);
        }
    };

    let options;
    // Query of the latest table request, and query that produced the rows on screen
    let lastQueryParams, loadedQueryParams;
    let pendingDeletes = 0, deletesOverlapped = false;

    const captureQueryParams = function(callback) {
        return function(params) {
            const queryParams = typeof callback == 'function' ? callback.call(this, params) : params;
            lastQueryParams = $.extend({}, queryParams);
            return queryParams;
        }
    };

    // A delete is pending from its request until its backfill is done. Overlapping deletes shift each other's
    // rows on the server, so they skip the backfill and the last one to finish refreshes the page.
    const trackDelete = function() {
        deletesOverlapped = pendingDeletes > 0;
        pendingDeletes++;
        return function() {
            pendingDeletes--;
            if (deletesOverlapped && !pendingDeletes) {
                deletesOverlapped = false;
                refresh();
            }
        }
    };

    const toggle_column_visibility = function() {
        if (localStorage[options.employee_id]) {
            const user_settings = JSON.parse(localStorage[options.employee_id]);
            user_settings[options.resource] && $.each(user_settings[options.resource], function(index, element) {
                element ? table().showColumn(index) : table().hideColumn(index);
            });
        }
    };

    const init = function (_options) {
        options = _options;
        enable_actions = enable_actions(options.enableActions);
        load_success = load_success(options.onLoadSuccess);
        const export_suffix = new Date().toISOString().slice(0, 16).replace(/(-|\s*|T|:)*/g,"");
        $('#table')
            .addClass("table-striped")
            .addClass("table-bordered")
            .bootstrapTable($.extend(options, {
            columns: options.headers,
            stickyHeader: true,
            url: options.resource + '/search',
            sidePagination: 'server',
            selectItemName: 'btSelectItem',
            pageSize: options.pageSize,
            pagination: true,
            search: options.resource || false,
            showColumns: true,
            clickToSelect: true,
            showExport: true,
            exportDataType: 'basic',
            exportTypes: ['json', 'xml', 'csv', 'txt', 'sql', 'excel', 'pdf'],
            exportOptions: {
                fileName: options.resource.replace(/.*\/(.*?)$/g, '$1') + "_" + export_suffix
            },
            onPageChange: function(response) {
                load_success(response);
                enable_actions();
            },
            toolbar: '#toolbar',
            uniqueId: options.uniqueId || 'id',
            queryParams: captureQueryParams(options.queryParams),
            trimOnSearch: false,
            onCheck: enable_actions,
            onUncheck: enable_actions,
            onCheckAll: enable_actions,
            onUncheckAll: enable_actions,
            onLoadSuccess: function(response) {
                loadedQueryParams = lastQueryParams;
                load_success(response);
                enable_actions();
            },
            onColumnSwitch : function(field, checked) {
                let user_settings = localStorage[options.employee_id];
                user_settings = (user_settings && JSON.parse(user_settings)) || {};
                user_settings[options.resource] = user_settings[options.resource] || {};
                user_settings[options.resource][field] = checked;
                localStorage[options.employee_id] = JSON.stringify(user_settings);
                dialog_support.init("a.modal-dlg");
            },
            loadingTemplate: function (loadingMessage) {
                return '<div class="loading-message text-center"><span class="glyphicon glyphicon-refresh glyphicon-refresh-animate"></span><span role="status">' + loadingMessage + '</span></div>';
            },
            loadingFontSize: '1em',
            queryParamsType: 'limit',
            iconSize: 'sm',
            silentSort: true,
            paginationVAlign: 'bottom',
            escape: true
        }));
        enable_actions();
        init_delete();
        init_restore();
        toggle_column_visibility();
        dialog_support.init("button.modal-dlg");
    };

    const init_delete = function (confirmMessage) {
        $("#delete").click(function(event) {
            do_action("delete")();
        });
    };

    const init_restore = function (confirmMessage) {
        $("#restore").click(function(event) {
            do_action("restore")();
        });
    };

    const refresh = function() {
        table().refresh();
    }

    const removeRowsAndBackfill = function(ids, finishDelete = trackDelete()) {
        const params = lastQueryParams;
        const rowId = row => String(row[options.uniqueId]);
        const loadedRows = () => table().getData({unfiltered: true});

        const removedIds = [].concat(ids).map(String);
        const rows = loadedRows();
        const remainingRows = rows.filter(row => !removedIds.includes(rowId(row)));
        const removedCount = rows.length - remainingRows.length;
        // Sales and expenses end each page with a totals row that has to be recalculated by the server
        const hasTotalsRow = rows.some(row => rowId(row) === '-');

        // load() keeps the order sent by the server, remove() and append() would sort the page again client-side
        table().load({total: table().options.totalRows - removedCount, rows: remainingRows});
        enable_actions();

        if (deletesOverlapped) {
            finishDelete();
            return;
        }
        // The rows on screen are not from the latest query while another page, search or filter is still loading
        const isLoading = params !== loadedQueryParams;
        if (!params || !params.limit || isLoading || hasTotalsRow || !removedCount || !remainingRows.length) {
            refresh();
            finishDelete();
            return;
        }

        const backfillParams = $.extend({}, params, {
            offset: params.offset + remainingRows.length,
            limit: params.limit - remainingRows.length
        });
        // Another page, search or filter was requested, or another delete started in the meantime
        const isOutdated = () => params !== lastQueryParams || deletesOverlapped;
        $.get(options.resource + '/search', backfillParams, function(response) {
            if (isOutdated()) {
                return;
            }
            const currentRows = loadedRows();
            const currentIds = currentRows.map(rowId);
            const newRows = response.rows.filter(row => !currentIds.includes(rowId(row)));
            const pageRows = currentRows.concat(newRows);
            // Rows with equal sort values have no fixed order, so the backfill can repeat a row that is already shown
            if (pageRows.length < Math.min(params.limit, response.total - params.offset)) {
                refresh();
                return;
            }
            table().load({total: response.total, rows: pageRows});
            load_success(response);
        }, 'json').fail(function() {
            isOutdated() || refresh();
        }).always(finishDelete);
    };

    const submit_handler = function(url) {
        return function (resource, response) {
            const id = response.id !== undefined ? response.id.toString() : "";
            if (!response.success) {
                $.notify(response.message, { type: 'danger' });
            } else {
                const message = response.message;
                const selector = rows_selector(response.id);
                const rows = $(selector.join(",")).length;
                if (rows > 0 && rows < 15) {
                    const ids = id.split(":");
                    $.get([url || resource + '/row', id].join("/"), {}, function (response) {
                        $.each(selector, function (index, element) {
                            const id = $(element).data('uniqueid');
                            table().updateByUniqueId({id: id, row: response[id] || response});
                        });
                        dialog_support.init("a.modal-dlg");
                        highlight_row(ids);
                    }, 'json');
                } else {
                    // Call hightlight function once after refresh
                    options.load_callback = function () {
                        enable_actions();
                        highlight_row(id);
                    };
                    refresh();
                }
                $.notify(message, {type: 'success' });
            }
            return false;
        };
    };

    const handle_submit = submit_handler();

    $.extend(table_support, {
        submit_handler: function(url) {
            this.handle_submit = submit_handler(url);
        },
        handle_submit: handle_submit,
        init: init,
        do_delete: do_action("delete"),
        do_restore: do_action("restore"),
        refresh : refresh,
        removeRowsAndBackfill: removeRowsAndBackfill,
        selected_ids : selected_ids,
    });

})(window.table_support = window.table_support || {}, jQuery);

(function(form_support, $) {

    form_support.error = {
        errorClass: "has-error",
        errorLabelContainer: "#error_message_box",
        wrapper: "li",
        highlight: function (e) {
            $(e).closest('.form-group').addClass('has-error');
        },
        unhighlight: function (e) {
            $(e).closest('.form-group').removeClass('has-error');
        }
    };

    form_support.handler = $.extend({

        submitHandler: function(form) {
            $(form).ajaxSubmit({
                success: function(response)
                {
                    $.notify(response.message, { type: response.success ? 'success' : 'danger' });
                },
                dataType: 'json'
            });
        },

        rules:
        {

        },

        messages:
        {

        }
    }, form_support.error);

})(window.form_support = window.form_support || {}, jQuery);

function number_sorter(a, b) {
    a = +a.replace(/[^\-0-9]+/g, '');
    b = +b.replace(/[^\-0-9]+/g, '');
    return a - b;
}
