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

        // === Wizard Functions ===

        // Load interfaces for wizard dropdowns
        function loadInterfaces(selectId, callback) {
            ajaxCall('/api/freevrrpd/wizard/getInterfaces', {}, function(data, status) {
                var select = $(selectId);
                select.empty();
                select.append('<option value="">{{ lang._("Select interface...") }}</option>');
                if (data.interfaces) {
                    $.each(data.interfaces, function(idx, iface) {
                        select.append('<option value="' + iface.id + '" data-ip="' + iface.ipaddr + '" data-subnet="' + iface.subnet + '">' +
                            iface.name + ' (' + iface.ipaddr + '/' + iface.subnet + ')' +
                        '</option>');
                    });
                }
                select.selectpicker('refresh');
                if (callback) callback(data);
            });
        }

        // Load VRIDs for teardown dropdown
        function loadVrids(selectId, callback) {
            ajaxCall('/api/freevrrpd/wizard/getVrids', {}, function(data, status) {
                var select = $(selectId);
                select.empty();
                select.append('<option value="">{{ lang._("Select VRRP group...") }}</option>');
                if (data.vrids) {
                    $.each(data.vrids, function(idx, vrid) {
                        select.append('<option value="' + vrid.uuid + '" data-address="' + vrid.addresses + '">' +
                            'VRID ' + vrid.serverid + ': ' + vrid.addresses + ' (' + vrid.interface + ')' +
                        '</option>');
                    });
                }
                select.selectpicker('refresh');
                if (callback) callback(data);
            });
        }

        // Setup Wizard Button
        $("#setupWizardBtn").click(function() {
            loadInterfaces('#wizard_setup_interface');
            $('#wizard_setup_newip').val('');
            $('#wizard_setup_subnet').val('24');
            $('#wizard_setup_vrid').val('1');
            $('#wizard_setup_priority').val('100');
            $('#wizard_setup_password').val('');
            $('#wizard_setup_preview').html('');
            $('#DialogSetupWizard').modal('show');
        });

        // Update preview when interface selected
        $('#wizard_setup_interface').change(function() {
            var selected = $(this).find(':selected');
            var currentIp = selected.data('ip');
            var currentSubnet = selected.data('subnet');
            if (currentIp) {
                $('#wizard_setup_preview').html(
                    '<p><b>{{ lang._("Current interface IP:") }}</b> ' + currentIp + '/' + currentSubnet + '</p>' +
                    '<p><b>{{ lang._("This IP will become the VRRP VIP") }}</b></p>'
                );
            }
        });

        // Preview Setup changes
        $("#wizard_setup_preview_btn").click(function() {
            var iface = $('#wizard_setup_interface').val();
            var newIp = $('#wizard_setup_newip').val();
            var newSubnet = $('#wizard_setup_subnet').val();

            if (!iface || !newIp) {
                BootstrapDialog.alert('{{ lang._("Please select an interface and enter the new IP address") }}');
                return;
            }

            ajaxCall('/api/freevrrpd/wizard/previewConvertToVip', {
                interface: iface,
                newIp: newIp,
                newSubnet: newSubnet
            }, function(data, status) {
                if (data.status === 'ok') {
                    var html = '';
                    // Show warnings first
                    if (data.preview.warnings && data.preview.warnings.length > 0) {
                        html += '<div class="alert alert-danger"><b>{{ lang._("Conflicts detected:") }}</b><ul>';
                        $.each(data.preview.warnings, function(idx, warning) {
                            html += '<li>' + warning + '</li>';
                        });
                        html += '</ul><p>{{ lang._("Proceeding may cause network conflicts!") }}</p></div>';
                    }
                    html += '<div class="alert alert-info"><b>{{ lang._("Changes to be applied:") }}</b><ul>';
                    $.each(data.preview.changes, function(idx, change) {
                        html += '<li>' + change + '</li>';
                    });
                    html += '</ul></div>';
                    $('#wizard_setup_preview').html(html);
                } else {
                    $('#wizard_setup_preview').html('<div class="alert alert-danger">' + data.message + '</div>');
                }
            });
        });

        // Apply Setup Wizard
        $("#wizard_setup_apply_btn").click(function() {
            var btn = $(this);
            btn.prop('disabled', true).html('<i class="fa fa-spinner fa-pulse"></i> {{ lang._("Applying...") }}');

            ajaxCall('/api/freevrrpd/wizard/convertToVip', {
                interface: $('#wizard_setup_interface').val(),
                newIp: $('#wizard_setup_newip').val(),
                newSubnet: $('#wizard_setup_subnet').val(),
                vrid: $('#wizard_setup_vrid').val(),
                priority: $('#wizard_setup_priority').val(),
                password: $('#wizard_setup_password').val()
            }, function(data, status) {
                btn.prop('disabled', false).html('{{ lang._("Apply") }}');
                if (data.status === 'ok') {
                    $('#DialogSetupWizard').modal('hide');
                    BootstrapDialog.show({
                        type: BootstrapDialog.TYPE_SUCCESS,
                        title: "{{ lang._('Success') }}",
                        message: data.message + '<br><br><b>{{ lang._("New interface IP:") }}</b> ' + data.newInterfaceIp + '<br><b>{{ lang._("VIP address:") }}</b> ' + data.vipAddress,
                        buttons: [{
                            label: "{{ lang._('OK') }}",
                            action: function(dialogRef) {
                                dialogRef.close();
                                location.reload();
                            }
                        }]
                    });
                } else {
                    BootstrapDialog.show({
                        type: BootstrapDialog.TYPE_DANGER,
                        title: "{{ lang._('Error') }}",
                        message: data.message
                    });
                }
            });
        });

        // Teardown Wizard Button
        $("#teardownWizardBtn").click(function() {
            loadVrids('#wizard_teardown_vrid');
            loadInterfaces('#wizard_teardown_interface');
            $('#wizard_teardown_preview').html('');
            $('#DialogTeardownWizard').modal('show');
        });

        // Preview Teardown changes
        $("#wizard_teardown_preview_btn").click(function() {
            var vridUuid = $('#wizard_teardown_vrid').val();
            var targetInterface = $('#wizard_teardown_interface').val();

            if (!vridUuid || !targetInterface) {
                BootstrapDialog.alert('{{ lang._("Please select a VRRP group and target interface") }}');
                return;
            }

            ajaxCall('/api/freevrrpd/wizard/previewConvertFromVip', {
                vridUuid: vridUuid,
                targetInterface: targetInterface
            }, function(data, status) {
                if (data.status === 'ok') {
                    var html = '<div class="alert alert-info"><b>{{ lang._("Changes to be applied:") }}</b><ul>';
                    $.each(data.preview.changes, function(idx, change) {
                        html += '<li>' + change + '</li>';
                    });
                    html += '</ul></div>';
                    $('#wizard_teardown_preview').html(html);
                } else {
                    $('#wizard_teardown_preview').html('<div class="alert alert-danger">' + data.message + '</div>');
                }
            });
        });

        // Apply Teardown Wizard
        $("#wizard_teardown_apply_btn").click(function() {
            var btn = $(this);
            btn.prop('disabled', true).html('<i class="fa fa-spinner fa-pulse"></i> {{ lang._("Applying...") }}');

            ajaxCall('/api/freevrrpd/wizard/convertFromVip', {
                vridUuid: $('#wizard_teardown_vrid').val(),
                targetInterface: $('#wizard_teardown_interface').val()
            }, function(data, status) {
                btn.prop('disabled', false).html('{{ lang._("Apply") }}');
                if (data.status === 'ok') {
                    $('#DialogTeardownWizard').modal('hide');
                    BootstrapDialog.show({
                        type: BootstrapDialog.TYPE_SUCCESS,
                        title: "{{ lang._('Success') }}",
                        message: data.message + '<br><br><b>{{ lang._("New interface IP:") }}</b> ' + data.newInterfaceIp,
                        buttons: [{
                            label: "{{ lang._('OK') }}",
                            action: function(dialogRef) {
                                dialogRef.close();
                                location.reload();
                            }
                        }]
                    });
                } else {
                    BootstrapDialog.show({
                        type: BootstrapDialog.TYPE_DANGER,
                        title: "{{ lang._('Error') }}",
                        message: data.message
                    });
                }
            });
        });
    });
</script>

<div class="alert alert-warning hidden" role="alert" id="carpWarning">
    <b>{{ lang._('Warning:') }}</b>
    {{ lang._('CARP Virtual IPs are configured on this system. Running both CARP and VRRP simultaneously may cause network conflicts. Disable the CARP conflict check only if you understand the implications.') }}
</div>

<ul class="nav nav-tabs" data-tabs="tabs" id="maintabs">
    <li class="active"><a data-toggle="tab" href="#general">{{ lang._('General') }}</a></li>
    <li><a data-toggle="tab" href="#vrids">{{ lang._('VRRP Groups') }}</a></li>
    <li><a data-toggle="tab" href="#wizard">{{ lang._('Migration Wizard') }}</a></li>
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
    <div id="wizard" class="tab-pane fade">
        <div class="content-box" style="padding: 1.5em;">
            <div class="alert alert-warning">
                <b>{{ lang._('Important:') }}</b>
                {{ lang._('These wizards modify interface IP addresses. Ensure you have console access before proceeding in case of connectivity issues.') }}
            </div>

            <div class="row">
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading">
                            <h3 class="panel-title">{{ lang._('Setup: Convert Interface IP to VIP') }}</h3>
                        </div>
                        <div class="panel-body">
                            <p>{{ lang._('Convert an existing interface IP address to a VRRP virtual IP. The interface will be assigned a new IP address.') }}</p>
                            <button class="btn btn-primary" id="setupWizardBtn" type="button">
                                <i class="fa fa-magic"></i> {{ lang._('Start Setup Wizard') }}
                            </button>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="panel panel-default">
                        <div class="panel-heading">
                            <h3 class="panel-title">{{ lang._('Teardown: Remove VIP and Assign to Interface') }}</h3>
                        </div>
                        <div class="panel-body">
                            <p>{{ lang._('Remove a VRRP virtual IP and assign it back to an interface as a regular IP address.') }}</p>
                            <button class="btn btn-warning" id="teardownWizardBtn" type="button">
                                <i class="fa fa-undo"></i> {{ lang._('Start Teardown Wizard') }}
                            </button>
                        </div>
                    </div>
                </div>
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

<!-- Setup Wizard Dialog -->
<div class="modal fade" id="DialogSetupWizard" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                <h4 class="modal-title">{{ lang._('Setup Wizard: Convert Interface IP to VIP') }}</h4>
            </div>
            <div class="modal-body">
                <div class="alert alert-info">
                    {{ lang._('This wizard will create a VRRP group using the current interface IP as the virtual IP, then assign a new IP to the interface.') }}
                </div>
                <div class="form-group">
                    <label>{{ lang._('Source Interface') }}</label>
                    <select id="wizard_setup_interface" class="selectpicker" data-live-search="true" data-width="100%"></select>
                </div>
                <div id="wizard_setup_preview"></div>
                <hr>
                <div class="form-group">
                    <label>{{ lang._('New Interface IP (after conversion)') }}</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="wizard_setup_newip" placeholder="192.168.1.2">
                        <span class="input-group-addon">/</span>
                        <input type="text" class="form-control" id="wizard_setup_subnet" value="24" style="max-width: 60px;">
                    </div>
                </div>
                <hr>
                <h5>{{ lang._('VRRP Settings') }}</h5>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label>{{ lang._('VRID') }}</label>
                            <input type="number" class="form-control" id="wizard_setup_vrid" value="1" min="1" max="255">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label>{{ lang._('Priority') }}</label>
                            <input type="number" class="form-control" id="wizard_setup_priority" value="100" min="0" max="255">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label>{{ lang._('Password (optional)') }}</label>
                            <input type="password" class="form-control" id="wizard_setup_password" maxlength="8">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">{{ lang._('Cancel') }}</button>
                <button type="button" class="btn btn-info" id="wizard_setup_preview_btn">{{ lang._('Preview Changes') }}</button>
                <button type="button" class="btn btn-primary" id="wizard_setup_apply_btn">{{ lang._('Apply') }}</button>
            </div>
        </div>
    </div>
</div>

<!-- Teardown Wizard Dialog -->
<div class="modal fade" id="DialogTeardownWizard" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                <h4 class="modal-title">{{ lang._('Teardown Wizard: Remove VIP and Assign to Interface') }}</h4>
            </div>
            <div class="modal-body" style="min-height: 400px;">
                <div class="alert alert-warning">
                    {{ lang._('This wizard will remove the VRRP virtual IP and assign it to the selected interface as a regular IP address.') }}
                </div>
                <div class="form-group" style="margin-bottom: 20px;">
                    <label>{{ lang._('VRRP Group to Remove') }}</label>
                    <select id="wizard_teardown_vrid" class="selectpicker" data-live-search="true" data-width="100%" data-size="5"></select>
                </div>
                <div class="form-group" style="margin-bottom: 20px;">
                    <label>{{ lang._('Target Interface (will receive the VIP address)') }}</label>
                    <select id="wizard_teardown_interface" class="selectpicker" data-live-search="true" data-width="100%" data-size="5"></select>
                </div>
                <div id="wizard_teardown_preview"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">{{ lang._('Cancel') }}</button>
                <button type="button" class="btn btn-info" id="wizard_teardown_preview_btn">{{ lang._('Preview Changes') }}</button>
                <button type="button" class="btn btn-warning" id="wizard_teardown_apply_btn">{{ lang._('Apply') }}</button>
            </div>
        </div>
    </div>
</div>
