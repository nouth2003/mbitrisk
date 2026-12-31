/**
* Make filter dropdown options html
* 
* @param options : value, name
* @param columnName : Dynammick risk tables column name
* @param select : Select container
* @param hidden_location_filters
*/
function makeFitlerOptionHTML(options, columnName, select, hidden_location_filters)
{
    options.forEach( function ( option ) {
        if(option.class !== undefined)
        {
            var dataClass = option.class;
        }
        else
        {
            var dataClass = "";
        }

        if( columnName == "location" && hidden_location_filters )
        {
            if(hidden_location_filters.indexOf(option.value) > -1)
            {
                select.append( '<option selected value="'+option.value+'" data-class="' + dataClass + '">'+option.text+'</option>' )
            }
            else
            {
                select.append( '<option value="'+option.value+'" data-class="' + dataClass + '">'+option.text+'</option>' )
            }
        }
        else
        {
            select.append( '<option value="'+option.value+'" data-class="' + dataClass + '">'+option.text+'</option>' )
        }
    });
}

/**
* Make HTML for filter else dropdown
* 
* @param index
* @param columnName
*/
function makeFilterNonDropdownHTML(index, columnName, fieldType)
{
    var HTML = '<div class="d-flex justify-content-center" style="min-width: 150px; text-align: center">';
    var date_format = $("#date_format").val();
    if(typeof(date_format) == "undefined") date_format = "YYYY-MM-DD";

    if(fieldType == "date" || columnName == "submission_date" || columnName == "review_date" || columnName == "planning_date" || columnName == "closure_date" || columnName == "mitigation_date")
    {
        HTML += '<input type="text" data-index="'+ index +'" class="dynamic-column-filter dynamic-column-text-filter form-control" placeholder="'+date_format+'" data-name="'+columnName+'">'
    }
    else if(columnName.indexOf("calculated_risk") !== -1 || columnName.indexOf("residual_risk") !== -1 || columnName.indexOf("contributing_likelihood") !== -1 || columnName.indexOf("contributing_impact") !== -1 || columnName == "classic_likelihood" || columnName == "classic_impact" || columnName == "days_open")
    {
        /**
        * >  : 0
        * >= : 1
        * =  : 2
        * <= : 3
        * <  : 4
        */
        HTML += '<SELECT style="max-width: 50px;" class="sub-filter-box-1 dynamic-column-filter dynamic-column-operator-filter form-control" data-index="'+ index +'" data-name="'+ columnName + "_operator" +'"><option value="0">></option><option value="1">>=</option><option value="2">=</option><option value="3"><=</option><option value="4"><</option></SELECT>&nbsp;&nbsp;<input style="max-width: 100px;" type="text" data-index="'+ index +'" class="sub-filter-box-2 dynamic-column-filter dynamic-column-text-filter form-control" data-name="'+columnName+'">';
    }
    else
    {
        HTML += '<input type="text" data-index="'+ index +'" class="dynamic-column-filter dynamic-column-text-filter form-control" data-name="'+columnName+'">';
    }
    
    HTML += '</div>';
    
    return HTML;
}

$(document).ready(function(){
    if($(".risk-datatable").length){
        var sortColumns = [["calculated_risk", "desc"], ["id", "asc"], ["subject", "asc"], ["residual_risk", "desc"]];
        var defaultSortColumnIndex = 0;
        var defaultSortColumn = sortColumns[$("#sort").val()];
        if(defaultSortColumn == undefined){
            defaultSortColumn = sortColumns[defaultSortColumnIndex];
        }
        var risk_columns = $("#risk_columns").val();
        var mitigation_columns = $("#mitigation_columns").val();
        var review_columns = $("#review_columns").val();
        var scoring_columns = $("#scoring_columns").val();
        var unassigned_columns = $("#unassigned_columns").val();
        var risk_mapping_columns = $("#risk_mapping_columns").val();
        var selected_columns = risk_columns.concat(mitigation_columns, review_columns, scoring_columns, unassigned_columns, risk_mapping_columns);
        var computedCeColumns = ["de", "ce_l", "ce_i", "total_ce", "target_ce_l", "target_ce_i"];
        var columnOptions = [];
        var columnNames = [];
        $(".risk-datatable tr.main th").each(function(index){
            var name = $(this).data('name');
            if(columnNames.indexOf(name) > -1){
                return;
            }
            columnNames.push(name);
            if(selected_columns.indexOf(name) == -1) {
                columnOptions.push(index);
            }
            if(defaultSortColumn != undefined && name == defaultSortColumn[0]) {
                defaultSortColumnIndex = index;
            }
        });
        
        // Save filter dropdown was changed or not
        var changedFitler = false;

        // Create multiselect of table column filter dropdowns
        var createMultiSelectColumnFilter = function(selfTable, filterContainer){
            filterContainer || (filterContainer = $(selfTable.table().header()).find('tr.filter'));
            $('.dynamic-column-dropdown-filter', filterContainer).multiselect({
                enableFiltering: true,
                buttonWidth: '100%',
                maxHeight: 150,
                numberDisplayed: 1,
                enableCaseInsensitiveFiltering: true,
                includeSelectAllOption: true,
                onSelectAll : function(){
                    changedFitler = true;
                },
                onDeselectAll : function(){
                    changedFitler = true;
                },
                onChange: function(){
                    changedFitler = true;
                },
                optionClass: function(element) {
                    return $(element).data('class');
                },

                onDropdownShown: function(){
                },
                onDropdownHide: function(){
                    if(changedFitler){
                        selfTable.draw()
                        changedFitler = false;
                    }
                }
            })
            selfTable.columns.adjust()
        }
        
        // Set initial_load to true
        var initial_load = true;
        
        // Set hidden_location_filters param
        if($("#hidden_location_filters").val())
        {
            var hidden_location_filters = $("#hidden_location_filters").val().split(",");
            initial_load = false;
        }
        else
        {
            var hidden_location_filters = false;
        }
        
        var riskDataTables = [];
        var unique = [];
        var unassigned_option = $("#unassigned_option").val();
        if($("#custom_column_filters").val()){
            var column_filters = JSON.parse($("#custom_column_filters").val());
            var field_values = [];
            for (var i = 0; i < column_filters.length; i++) {
                field_values[column_filters[i][0]] = column_filters[i][1];
            }
        } else column_filters = [];
        var columnFilters = [];
        var orderColumnName = "";
        var orderDir = "";
        $(".risk-datatable").each(function(index){
            var $this = $(this);
            var table_columns = [];
            var risk_cell_indexs = [];
            var computed_ce_column_indexes = [];
            $('tr.main th', $this).each(function(index){
                var column_name = $(this).data('name');
                table_columns[index] = column_name;
                if(column_name.indexOf("calculated_risk") !== -1 || column_name.indexOf("residual_risk") !== -1) risk_cell_indexs.push(index);
                if(computedCeColumns.indexOf(column_name) !== -1) computed_ce_column_indexes.push(index);
            });

            // Attaching to the event that's fired BEFORE the xhr
            $this.on('preXhr.dt', function(e, settings, data) {
            	// to go through the column data being sent
            	$.each( data['columns'], function( index, column ){
            		// and remove those that aren't used on the server side
            		// to be able to stay below PHP's default `max_input_vars` setting(1000)
            		delete column['data'];
            		delete column['searchable'];
            		delete column['orderable'];
            		delete column['search'];
            	});
            });

            var riskDatatable = $this.DataTable({
                scrollX: true,
                searchDelay: 1500,
                orderCellsTop: true,
                deferRender: false,
                pagingType: 'simple_numbers',
                pageLength: 10,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'ALL']],
                columns: table_columns.map(function(columnName) {
                    return { data: columnName };
                }),
                ajax: {
                    url:  BASE_URL + '/api/reports/dynamic',
                    type: "post",
                    data: function(d) {
                        d.status        = $("#status").val();
                        d.group         = $("#group").val();
                        d.sort          = $("#sort").val();
                        d.group_value   = $this.data('group');
                        d.table_columns = table_columns;

                        if ($("#pie_filter").length && $("#pie_filter").val()) {
                            d.pie_filter = $("#pie_filter").val();
                        }

                        if ($("#forced_owner_id").length && $("#forced_owner_id").val()) {
                            d.forced_owner_id = $("#forced_owner_id").val();
                        }

                        if ($("#user_filter").length && $("#user_filter").val() == "1") {
                            d.user_filter = 1;
                        }
                        
                        // Set params in risks_by_teams page
                        if ($("#teams").length) {
                            d.teams             = $("#teams").val();
                            d.owners            = $("#owners").val();
                            d.regulations       = $("#regulations").val();
                            if ($("#dynamic_optional_filters").length) {
                                // Dynamic risk report: filters are optional (no scope change).
                                d.optional_filters = 1;
                            } else {
                                d.risks_by_team = 1;
                            }
                        } 
                        
                        // Open risks in view-only mode (read-only report)
                        if ($("#view_only_report").length && $("#view_only_report").val() == "1") {
                            d.view_only = 1;
                        } 
                        
                        d.columnFilters = {};
                        if($('.dynamic-column-filter', $this).length)
                        {
                            $('tr.filter .dynamic-column-filter', riskDatatable.table().header()).each(function(){
                                var name = $(this).data('name');
                                d.columnFilters[name] = $(this).val();
                            })
                        }

//                        if($('.dynamic-column-text-filter', $this).length)
//                        {
//                            $('tr.filter .dynamic-column-text-filter', riskDatatable.table().header()).each(function(){
//                                var name = $(this).data('name');
//                                d.columnFilters[name] = $(this).val();
//                            })
//                        }
                        
                    },
                    error: function(xhr,status,error){
                        retryCSRF(xhr, this);
                    }
                },
                order: [[defaultSortColumnIndex, defaultSortColumn[1]]],
                columnDefs : [
                    {
                        "targets" : columnOptions,
                        "visible" : false
                    },
                    {
                        "targets" : risk_cell_indexs,
                        "className" : "risk-cell",
                    },
                    {
                        "targets" : computed_ce_column_indexes,
                        "orderable" : false,
                        "searchable" : false,
                    },
                ],
                initComplete: function(){
                    var api = this.api();
                    var params = {};
                        params.status        = $("#status").val();
                        params.group         = $("#group").val();
                        params.sort          = $("#sort").val();
                        params.group_value   = $this.data('group');
                        params.risks_by_team = $("#risks_by_team").val();
                        params.teams         = $("#teams").val();
                        params.owners        = $("#owners").val();

                        if ($("#user_filter").length && $("#user_filter").val() == "1") {
                            params.user_filter = 1;
                        }

                        if ($("#pie_filter").length && $("#pie_filter").val()) {
                            params.pie_filter = $("#pie_filter").val();
                        }
                        
                        // Get Unique Data For Each Columns
                        $("tr.filter th", api.table().header()).each(function(){
                            $(this).html("");
                        });

                        $.ajax({
                            type: "POST",
                            url: BASE_URL + "/api/reports/dynamic_unique_column_data",
                            data: params,
                            dataType: 'json',
                            success: function(data){

                                // For visible columns on datatable
                                $("tr.filter th", api.table().header()).each(function(){
                                    var column = $(this);

                                    var columnName = column.data('name').toLowerCase();
                                    var options = data[columnName];
                                    column.html("");
                                    if(computedCeColumns.indexOf(columnName) !== -1){
                                        column.html("<span class='text-muted'>—</span>");
                                    }
                                    else if(options === undefined){
                                        $(makeFilterNonDropdownHTML(index, columnName)).appendTo( column );
                                    }
                                    else if(options.field_type){
                                        $(makeFilterNonDropdownHTML(index, columnName, options.field_type)).appendTo( column );
                                    }
                                    else{
                                        var select = $('<select class="dynamic-column-dropdown-filter dynamic-column-filter form-control" data-index="'+ index +'" data-name="'+columnName+'" multiple><option value="_empty">'+unassigned_option+'</option></select>').appendTo( column );
                                        makeFitlerOptionHTML(options, columnName, select, hidden_location_filters);

                                    }
                                })
                                $("tr.filter", api.table().header()).show()


                                // For hidden columns on datatable
                                api.columns().every( function () {
                                    var column = this;
                                    // If this is hidden column, save dropdown html in hidden tag
                                    if(!column.visible())
                                    {
                                        var columnName = $(column.header()).data('name').toLowerCase();
                                        var options = data[columnName];
                                        var $hiddenContainerObj = $('<div class="hidden-container"></div>').appendTo( $(column.header()) );
                                        if(computedCeColumns.indexOf(columnName) !== -1){
                                            $hiddenContainerObj.html("<span class='text-muted'>—</span>");
                                        }
                                        else if(options === undefined){
                                            $hiddenContainerObj.html(makeFilterNonDropdownHTML(index, columnName));
                                        }
                                        else if(options.field_type){
                                            $hiddenContainerObj.html(makeFilterNonDropdownHTML(index, columnName, options.field_type));
                                        }
                                        else{
                                            $hiddenContainerObj.html('<select class="dynamic-column-filter dynamic-column-dropdown-filter form-control" data-index="'+ index +'" data-name="'+columnName+'" multiple></select>');
                                            makeFitlerOptionHTML(options, columnName, $("select", $hiddenContainerObj), hidden_location_filters);
                                        }
                                    }
                                });
                                if(column_filters.length > 0){
                                    $("tr.filter .dynamic-column-filter", api.table().header()).each(function(i){
                                        var data_name = $(this).attr('data-name');
                                        $(this).val(field_values[data_name]);
                                    });
                                    setTimeout(function(){api.draw();},1);
                                }

                                createMultiSelectColumnFilter(api);

                                if(!initial_load){
                                    api.draw();
                                } else {
                                    // Have to create the group header here because the previous solution (create the html and then let the datatable figure out what to use as the column headers)
                                    // stopped working as the 2.0 version improved its handling of complex headers, but I couldn't find a way to make the datatable logic ignore the group header  

                                    let $header = $(api.table().header());
                                    let header_title = $header.attr('data-group-header-title');

                                    // The data is only here if it's a grouped datatable
                                    if (typeof header_title !== 'undefined' && header_title !== false) {
                                        let header_colspan = $header.attr('data-group-header-colspan');

                                        // Adding the group header row
                                        $header.prepend($('<tr>').append($('<th>', {colspan: header_colspan}).append($('<div>', {class:'d-flex justify-content-center cursor-default', text: header_title}))));
                                    }
                                }
                            },
                            error: function(xhr,status,error){
                                if(!retryCSRF(xhr, this))
                                {
                                }
                            }
                        });
                    $('.download-by-group').html("<i class='fa fa-download' aria-hidden='true'></i>");
        			$('.print-by-group').html("<i class='fa fa-print' aria-hidden='true'></i>");
                }
            });

            riskDataTables.push(riskDatatable);
            riskDatatable.on( 'xhr', function () {
                let riskDatatableParams = riskDatatable.ajax.params();

                if (riskDatatableParams.columnFilters) {
                    columnFilters = riskDatatableParams.columnFilters;

                    if (riskDatatableParams.order && riskDatatableParams.order.length > 0) {
                        var orderColumnIndex = riskDatatableParams.order[0].column;
                        orderColumnName = riskDatatableParams.columns[orderColumnIndex].name;
                        orderDir = riskDatatableParams.order[0].dir;
                    }
                } 
            });
        });

        $(".expand-all").click(function(e){
            e.preventDefault();
            $(".view-all").click();
        });
        
        // Event by text column filter
        $("body").on("change", '.dynamic-column-text-filter', function(){
            var tableIndex = $(this).data("index");
            riskDataTables[tableIndex].draw();
        })
        
        // Event by operator column filter
        $("body").on("change", '.dynamic-column-operator-filter', function(){
            // If Column to have operator has text value, redraw table by change event
            if($(this).parent().find(".dynamic-column-text-filter").val())
            {
                var tableIndex = $(this).data("index");
                riskDataTables[tableIndex].draw();
            }
        })
            
        $("body").on("click", '.download-by-group', function(){
            // $("#get_risks_by").attr('target', '_blank');
            var filter_params = {
                column_filters : columnFilters
            }
            var filter_uri = $.param( filter_params);
            var group_value = encodeURIComponent($(this).closest('.dt-container').find(".risk-datatable").data('group'));
            document.get_risks_by.action += "?option=download-by-group&group_value=" + group_value + "&order_column=" + orderColumnName + "&order_dir=" + orderDir + "&" + filter_uri;
            document.get_risks_by.submit();
            document.get_risks_by.action = "";
            // $("#get_risks_by").attr('target', '');
        })
        $("body").on("click", '.print-by-group', function(){
            // $("#get_risks_by").attr('target', '_blank');
            var group_value = encodeURIComponent($(this).closest('.dt-container').find(".risk-datatable").data('group'));
            var status = $("#status").val();
            var group = $("#group").val();
            var sort = $("#sort").val();
            var filter_params = {
                column_filters : columnFilters
            }
            var filter_uri = $.param( filter_params);
            var url = "print_by_group.php?group=" + group + "&status=" + status + "&sort=" + sort + "&group_value=" + group_value + "&order_column=" + orderColumnName + "&order_dir=" + orderDir + "&" + filter_uri;
            window.open(url,'_blank');
        });
        var selected_all = false;
        $('#column-selections-container .multiselect').multiselect({
            enableFiltering: true,
            buttonWidth: '100%',
            maxHeight: 250,
            numberDisplayed: 1,
            includeSelectAllOption: true,
            enableCaseInsensitiveFiltering: true,
            onSelectAll : function(){
                selected_all = true;
            },
            onDeselectAll : function(){
                selected_all = true;
            },
            onChange: function(option, checked, select){
                var option_value = $(option).val();
                for(var key in riskDataTables){
                    var column = riskDataTables[key].column("th[data-name='"+ option_value +"']");
                    if(checked == true){
                        column.visible(true);
                        // The TH element to show filter html
                        var targetTH = $("tr.filter th[data-name='"+ option_value +"']", riskDataTables[key].table().header());

                        // If this element was hidden on loading, add filter content to the TH element and create multi dropdown
                        if($(".hidden-container", column.header()).length > 0)
                        {
                            targetTH.html($(".hidden-container", column.header()).html());
                            createMultiSelectColumnFilter(riskDataTables[key], targetTH);
                            $(".hidden-container", column.header()).remove();
                        }
                    }else{
                        column.visible(false);
                    }
                }
                return true;
            },
            onDropdownHide: function(){
                $('#selections').block({
                    message: 'Processing',
                    css: { border: '1px solid black', background: '#ffffff', zIndex:100001 }
                });
                setTimeout(function(){
                    var risk_columns = $("#risk_columns").val()?$("#risk_columns").val():[];
                    var mitigation_columns = $("#mitigation_columns").val()?$("#mitigation_columns").val():[];
                    var review_columns = $("#review_columns").val()?$("#review_columns").val():[];
                    var scoring_columns = $("#scoring_columns").val()?$("#scoring_columns").val():[];
                    var unassigned_columns = $("#unassigned_columns").val()?$("#unassigned_columns").val():[];
                    var risk_mapping_columns = $("#risk_mapping_columns").val()?$("#risk_mapping_columns").val():[];
                    var selected_columns = risk_columns.concat(mitigation_columns, review_columns, scoring_columns, unassigned_columns, risk_mapping_columns);
                    if(selected_all == true) {
                        visible_column("risk_columns", selected_columns);
                        visible_column("mitigation_columns", selected_columns);
                        visible_column("review_columns", selected_columns);
                        visible_column("scoring_columns", selected_columns);
                        visible_column("unassigned_columns", selected_columns);
                        visible_column("risk_mapping_columns", risk_mapping_columns);
                    }
                    $.ajax({
                        type: "POST",
                        url: BASE_URL + "/api/set_custom_display",
                        data: {
                            columns: selected_columns,
                        },
                        success: function(data){
                            $("#selections").unblock();
                        },
                        error: function(xhr,status,error){
                            if(!retryCSRF(xhr, this))
                            {
                            }
                        }
                    });
                    selected_all = false;
                },200);

                return true;
            },
       });
    }
    
    $("#export-dynamic-risk-report").click(function(e){
        // $("#get_risks_by").attr('target', '_blank');
        var filter_params = {
            column_filters : columnFilters
        }
        var filter_uri = $.param( filter_params);
        document.get_risks_by.action += (document.get_risks_by.action.indexOf('?') !== -1  ? "&" : "?") + "option=download&order_column=" + orderColumnName + "&order_dir=" + orderDir + "&" + filter_uri;
        document.get_risks_by.submit();
        document.get_risks_by.action = "";
        // $("#get_risks_by").attr('target', '');
    });

    $("#export-my-risks-xlsx, #export-risks-xlsx").click(function(e){
        e.preventDefault();

        var form = document.getElementById('get_risks_by');
        if (!form) {
            return;
        }

        var exportAll = $(this).attr('id') === 'export-risks-xlsx' || ($('#export_scope').length && $('#export_scope').val() === 'all');
        var exportAction = exportAll ? 'export_dynamic_all_risks_xlsx.php' : 'export_dynamic_my_risks_xlsx.php';

        var risk_columns = $("#risk_columns").val() ? $("#risk_columns").val() : [];
        var mitigation_columns = $("#mitigation_columns").val() ? $("#mitigation_columns").val() : [];
        var review_columns = $("#review_columns").val() ? $("#review_columns").val() : [];
        var scoring_columns = $("#scoring_columns").val() ? $("#scoring_columns").val() : [];
        var unassigned_columns = $("#unassigned_columns").val() ? $("#unassigned_columns").val() : [];
        var risk_mapping_columns = $("#risk_mapping_columns").val() ? $("#risk_mapping_columns").val() : [];

        // When exporting ALL risks, include every available field/column
        // instead of only the columns currently selected on the form.
        if (exportAll) {
            risk_columns = $("#risk_columns option").map(function(){ return $(this).val(); }).get();
            mitigation_columns = $("#mitigation_columns option").map(function(){ return $(this).val(); }).get();
            review_columns = $("#review_columns option").map(function(){ return $(this).val(); }).get();
            scoring_columns = $("#scoring_columns option").map(function(){ return $(this).val(); }).get();
            unassigned_columns = $("#unassigned_columns option").map(function(){ return $(this).val(); }).get();
            risk_mapping_columns = $("#risk_mapping_columns option").map(function(){ return $(this).val(); }).get();
        }

        var selected_columns = risk_columns.concat(mitigation_columns, review_columns, scoring_columns, unassigned_columns, risk_mapping_columns);

        var oldAction = form.action;
        var oldMethod = form.method;

        var tmpColumns = document.createElement('input');
        tmpColumns.type = 'hidden';
        tmpColumns.name = 'columns';
        tmpColumns.value = JSON.stringify(selected_columns);

        var tmpFilters = document.createElement('input');
        tmpFilters.type = 'hidden';
        tmpFilters.name = 'columnFilters';
        tmpFilters.value = JSON.stringify(columnFilters);

        form.appendChild(tmpColumns);
        form.appendChild(tmpFilters);

        form.method = 'post';
        form.action = exportAction;
        form.submit();

        form.removeChild(tmpColumns);
        form.removeChild(tmpFilters);
        form.action = oldAction;
        form.method = oldMethod;
    });

    $("#export-my-risks-custom").click(function(e){
        e.preventDefault();

        var form = document.getElementById('get_risks_by');
        if (!form) {
            return;
        }

        var oldAction = form.action;
        var oldMethod = form.method;

        // Collect the active column filters from the datatable's current ajax
        // params (the authoritative source) as a plain {name: value} object.
        var currentColumnFilters = {};
        $(".risk-datatable").each(function(index){
            if (riskDataTables[index]) {
                var params = riskDataTables[index].ajax.params();
                if (params && params.columnFilters) {
                    for (var key in params.columnFilters) {
                        if (params.columnFilters.hasOwnProperty(key)) {
                            currentColumnFilters[key] = params.columnFilters[key];
                        }
                    }
                }
            }
        });

        // Get form values for status, sort, group
        var status = $("#status").val() || "0";
        var sort = $("#sort").val() || "0";
        var group = $("#group").val() || "0";

        // Create hidden inputs for all required parameters
        var tmpStatus = document.createElement('input');
        tmpStatus.type = 'hidden';
        tmpStatus.name = 'status';
        tmpStatus.value = status;

        var tmpSort = document.createElement('input');
        tmpSort.type = 'hidden';
        tmpSort.name = 'sort';
        tmpSort.value = sort;

        var tmpGroup = document.createElement('input');
        tmpGroup.type = 'hidden';
        tmpGroup.name = 'group';
        tmpGroup.value = group;

        var tmpFilters = document.createElement('input');
        tmpFilters.type = 'hidden';
        tmpFilters.name = 'columnFilters';
        tmpFilters.value = JSON.stringify(currentColumnFilters);

        // Add all temporary inputs to form
        form.appendChild(tmpStatus);
        form.appendChild(tmpSort);
        form.appendChild(tmpGroup);
        form.appendChild(tmpFilters);

        // Optional Team / Owner / Control Regulation filters (dynamic_risk_report.php).
        // These are sent so the export matches the currently displayed risk table.
        var tmpTeams, tmpOwners, tmpRegulations, tmpOptional;
        if ($("#dynamic_optional_filters").length) {
            tmpTeams = document.createElement('input');
            tmpTeams.type = 'hidden';
            tmpTeams.name = 'teams';
            tmpTeams.value = ($("#teams").val() || []).join(',');

            tmpOwners = document.createElement('input');
            tmpOwners.type = 'hidden';
            tmpOwners.name = 'owners';
            tmpOwners.value = ($("#owners").val() || []).join(',');

            tmpRegulations = document.createElement('input');
            tmpRegulations.type = 'hidden';
            tmpRegulations.name = 'regulations';
            tmpRegulations.value = ($("#regulations").val() || []).join(',');

            tmpOptional = document.createElement('input');
            tmpOptional.type = 'hidden';
            tmpOptional.name = 'optional_filters';
            tmpOptional.value = '1';

            form.appendChild(tmpTeams);
            form.appendChild(tmpOwners);
            form.appendChild(tmpRegulations);
            form.appendChild(tmpOptional);
        }

        form.method = 'post';
        var exportAllCustom = $('#export_scope').length && $('#export_scope').val() === 'all';
        form.action = exportAllCustom ? 'export_report_all_risks.php' : 'export_report_my_risks.php';
        form.submit();

        // Remove all temporary inputs
        form.removeChild(tmpStatus);
        form.removeChild(tmpSort);
        form.removeChild(tmpGroup);
        form.removeChild(tmpFilters);
        if (tmpTeams) {
            form.removeChild(tmpTeams);
            form.removeChild(tmpOwners);
            form.removeChild(tmpRegulations);
            form.removeChild(tmpOptional);
        }
        form.action = oldAction;
        form.method = oldMethod;
    });

    // Download the "Open Risks by Team" report: reuse the team/owner multiselects
    // and the current column filters to export exactly the risks shown in the table.
    $("#export-risks-by-team").click(function(e){
        e.preventDefault();

        var form = document.getElementById('risks_by_teams_form');
        if (!form) {
            return;
        }

        var oldAction = form.action;
        var oldMethod = form.method;

        // Column filters come from the datatable's current ajax params.
        var currentColumnFilters = {};
        $(".risk-datatable").each(function(index){
            if (riskDataTables[index]) {
                var params = riskDataTables[index].ajax.params();
                if (params && params.columnFilters) {
                    for (var key in params.columnFilters) {
                        if (params.columnFilters.hasOwnProperty(key)) {
                            currentColumnFilters[key] = params.columnFilters[key];
                        }
                    }
                }
            }
        });

        var teams = $("#teams").val() || [];
        var owners = $("#owners").val() || [];
        var regulations = $("#regulations").val() || [];

        var tmpFilters = document.createElement('input');
        tmpFilters.type = 'hidden';
        tmpFilters.name = 'columnFilters';
        tmpFilters.value = JSON.stringify(currentColumnFilters);

        var tmpTeams = document.createElement('input');
        tmpTeams.type = 'hidden';
        tmpTeams.name = 'teams';
        tmpTeams.value = Array.isArray(teams) ? teams.join(',') : teams;

        var tmpOwners = document.createElement('input');
        tmpOwners.type = 'hidden';
        tmpOwners.name = 'owners';
        tmpOwners.value = Array.isArray(owners) ? owners.join(',') : owners;

        var tmpRegulations = document.createElement('input');
        tmpRegulations.type = 'hidden';
        tmpRegulations.name = 'regulations';
        tmpRegulations.value = Array.isArray(regulations) ? regulations.join(',') : regulations;

        form.appendChild(tmpFilters);
        form.appendChild(tmpTeams);
        form.appendChild(tmpOwners);
        form.appendChild(tmpRegulations);

        form.method = 'post';
        form.action = 'export_report_risks_by_team.php';
        form.submit();

        form.removeChild(tmpFilters);
        form.removeChild(tmpTeams);
        form.removeChild(tmpOwners);
        form.removeChild(tmpRegulations);
        form.action = oldAction;
        form.method = oldMethod;
    });
    $("#export-risks-and-assets-report, #export-risks-and-controls-report").click(function(e){
        document.select_report.action += (document.select_report.action.indexOf('?') !== -1  ? "&" : "?") + "option=download";
        document.select_report.submit();
        document.select_report.action = "";
    });
    function visible_column(selectID, selected_columns){
        $("#"+selectID).find("option").each(function(index){
            var option_value = $(this).val();
            for(var key in riskDataTables){
                var column = riskDataTables[key].column("th[data-name='"+ option_value +"']");
                if(selected_columns.indexOf(option_value) > -1) {
                    column.visible(true);
                    var targetTH = $("tr.filter th[data-name='"+ option_value +"']", riskDataTables[key].table().header());

                    // If this element was hidden on loading, add filter content to the TH element and create multi dropdown
                    if($(".hidden-container", column.header()).length > 0)
                    {
                        targetTH.html($(".hidden-container", column.header()).html());
                        createMultiSelectColumnFilter(riskDataTables[key], targetTH);
                        $(".hidden-container", column.header()).remove();
                    }
                } else {
                    column.visible(false);
                }
            }
        });

    }
    
})