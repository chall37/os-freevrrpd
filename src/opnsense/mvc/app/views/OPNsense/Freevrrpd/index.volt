{#
 # FreeVRRPd - RFC 2338 VRRP Implementation
 #}

<script>
    $( document ).ready(function() {
        // Check for CARP conflicts on page load
        ajaxCall('/api/freevrrpd/settings/checkCarp', {}, function(data, status) {
            if (data.hasCarp) {
                $('#carpWarning').removeClass('hidden');
            }
        });

        // Load general settings form
        mapDataToFormUI({'frm_GeneralSettings': "/api/freevrrpd/settings/get"}).done(function(){
            formatTokenizersUI();
            $('.selectpicker').selectpicker('refresh');
        });

        // Initialize VRID grid
        $("#grid-vrids").UIBootgrid({
            'search': '/api/freevrrpd/settings/searchVrid',
            'get': '/api/freevrrpd/settings/getVrid/',
            'set': '/api/freevrrpd/settings/setVrid/',
            'add': '/api/freevrrpd/settings/addVrid/',
            'del': '/api/freevrrpd/settings/delVrid/',
            'toggle': '/api/freevrrpd/settings/toggleVrid/'
        });

        // Save button handler
        $("#saveAct").click(function(){
            saveFormToEndpoint("/api/freevrrpd/settings/set", 'frm_GeneralSettings', function(){
                $("#saveAct_progress").addClass("fa fa-spinner fa-pulse");
                ajaxCall("/api/freevrrpd/service/reconfigure", {}, function(data, status) {
                    $("#saveAct_progress").removeClass("fa fa-spinner fa-pulse");
                    if (data.status === 'error') {
                        BootstrapDialog.show({
                            type: BootstrapDialog.TYPE_DANGER,
                            title: "{{ lang._('Error') }}",
                            message: data.message,
                            buttons: [{
                                label: "{{ lang._('Close') }}",
                                action: function(dialogRef) {
                                    dialogRef.close();
                                }
                            }]
                        });
                    } else {
                        updateServiceControlUI('freevrrpd');
                    }
                });
            });
        });

        // Update service status on load
        updateServiceControlUI('freevrrpd');
    });
</script>

<div class="alert alert-warning hidden" role="alert" id="carpWarning">
    <b>{{ lang._('Warning:') }}</b>
    {{ lang._('CARP Virtual IPs are configured on this system. Running both CARP and VRRP simultaneously may cause network conflicts. Disable the CARP conflict check only if you understand the implications.') }}
</div>

<ul class="nav nav-tabs" data-tabs="tabs" id="maintabs">
    <li class="active"><a data-toggle="tab" href="#general">{{ lang._('General') }}</a></li>
    <li><a data-toggle="tab" href="#vrids">{{ lang._('VRRP Groups') }}</a></li>
</ul>

<div class="tab-content content-box">
    <div id="general" class="tab-pane fade in active">
        <div class="content-box" style="padding-bottom: 1.5em;">
            {{ partial("layout_partials/base_form",['fields':generalForm,'id':'frm_GeneralSettings'])}}
        </div>
    </div>
    <div id="vrids" class="tab-pane fade">
        <table id="grid-vrids" class="table table-condensed table-hover table-striped" data-editDialog="DialogVrid" data-editAlert="vridChangeMessage">
            <thead>
                <tr>
                    <th data-column-id="uuid" data-type="string" data-identifier="true" data-visible="false">{{ lang._('ID') }}</th>
                    <th data-column-id="enabled" data-width="6em" data-type="boolean" data-formatter="rowtoggle">{{ lang._('Enabled') }}</th>
                    <th data-column-id="serverid" data-type="string">{{ lang._('VRID') }}</th>
                    <th data-column-id="interface" data-type="string">{{ lang._('Interface') }}</th>
                    <th data-column-id="priority" data-type="string">{{ lang._('Priority') }}</th>
                    <th data-column-id="addresses" data-type="string">{{ lang._('Virtual IPs') }}</th>
                    <th data-column-id="description" data-type="string">{{ lang._('Description') }}</th>
                    <th data-column-id="commands" data-width="7em" data-formatter="commands" data-sortable="false">{{ lang._('Commands') }}</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
            <tfoot>
                <tr>
                    <td></td>
                    <td>
                        <button data-action="add" type="button" class="btn btn-xs btn-primary"><span class="fa fa-fw fa-plus"></span></button>
                        <button data-action="deleteSelected" type="button" class="btn btn-xs btn-default"><span class="fa fa-fw fa-trash-o"></span></button>
                    </td>
                </tr>
            </tfoot>
        </table>
        <div class="col-md-12">
            <div id="vridChangeMessage" class="alert alert-info" style="display: none" role="alert">
                {{ lang._('Changes have been made. Click Save to apply and restart the service.') }}
            </div>
        </div>
    </div>
</div>

<section class="page-content-main">
    <div class="content-box">
        <div class="col-md-12">
            <br/>
            <button class="btn btn-primary" id="saveAct" type="button">
                <b>{{ lang._('Save') }}</b> <i id="saveAct_progress"></i>
            </button>
        </div>
    </div>
</section>

{{ partial("layout_partials/base_dialog",['fields':vridForm,'id':'DialogVrid','label':lang._('Edit VRRP Group')])}}
