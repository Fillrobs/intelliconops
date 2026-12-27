<div class="modal fade" id="blueprintStudioHelp" tabindex="-1" aria-labelledby="blueprintStudioHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <h2 class="modal-title h4" id="blueprintStudioHelpTitle"><i class="bi bi-question-circle text-primary me-2"></i>Blueprint Studio help</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p>Blueprint Studio brings the reusable infrastructure definition, request contract, automation steps and change-review history into one place. Use the editors to prepare a version that can later be requested from the catalogue.</p>

                <ul class="nav nav-pills flex-wrap gap-1 border-bottom pb-3 mb-4" role="tablist" aria-label="Studio help topics">
                    <li class="nav-item" role="presentation"><button class="nav-link active" id="studioHelpLifecycleTab" type="button" role="tab" data-bs-toggle="pill" data-bs-target="#studioHelpLifecycle" aria-controls="studioHelpLifecycle" aria-selected="true">Editing and approval</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" id="studioHelpOpenTofuTab" type="button" role="tab" data-bs-toggle="pill" data-bs-target="#studioHelpOpenTofu" aria-controls="studioHelpOpenTofu" aria-selected="false">OpenTofu explained</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" id="studioHelpTabsTab" type="button" role="tab" data-bs-toggle="pill" data-bs-target="#studioHelpTabs" aria-controls="studioHelpTabs" aria-selected="false">All Studio tabs</button></li>
                </ul>

                <div class="tab-content">
                    <section class="tab-pane fade show active" id="studioHelpLifecycle" role="tabpanel" aria-labelledby="studioHelpLifecycleTab" tabindex="0">
                        <h3 class="h5">Status, version and revision</h3>
                        <dl class="row small mb-3">
                            <dt class="col-md-3">Status</dt><dd class="col-md-9">A draft can be edited by an authorised author. A published version is frozen for execution. Retired versions are unavailable for new requests. A pending review locks editing until it is decided or withdrawn.</dd>
                            <dt class="col-md-3">Version</dt><dd class="col-md-9">The release identifier, such as <code>1.0.3</code>. Create an editable draft with a new version number to change published source.</dd>
                            <dt class="col-md-3">Revision</dt><dd class="col-md-9">The saved edit number within the draft. Each save creates a new revision and invalidates the previous validation result.</dd>
                            <dt class="col-md-3">Bundle checksum</dt><dd class="col-md-9">A fingerprint of the saved Blueprint source. The review and later execution are bound to the exact version and checksum. The header shows a shortened fingerprint.</dd>
                            <dt class="col-md-3">Validation</dt><dd class="col-md-9">Passed or failed describes the checks for the saved revision. Stale means the draft has changed since validation. See the Validation tab for details.</dd>
                        </dl>

                        <h3 class="h5 mt-4">How to make a change</h3>
                        <ol class="small mb-3">
                            <li class="mb-2"><strong>Create or edit a draft.</strong> Use the structured editors, raw JSON, or an AI revision proposal. All editors share the same draft source.</li>
                            <li class="mb-2"><strong>Save draft source.</strong> The save button persists your edits together and updates the revision and fingerprint.</li>
                            <li class="mb-2"><strong>Validate saved revision.</strong> Studio checks the source contracts, workflow structure, applicable standards and supported automation syntax. This establishes whether the revision is ready for review.</li>
                            <li class="mb-2"><strong>Submit for review.</strong> Include an optional change comment. An independent authorised reviewer approves or declines the exact saved revision. Approval publishes it.</li>
                            <li><strong>Request from the catalogue.</strong> An eligible user can request the approved version for an allowed target group. Governed execution requires operator release and any applicable operational or saved-plan approval.</li>
                        </ol>

                        <div class="alert alert-info small mb-3"><strong>Approval at different stages.</strong> The independent version review approves the reusable definition. The Overview option <em>Requires approval</em> controls additional operational approval for requests. An OpenTofu deployment also requires review of its concrete saved infrastructure plan.</div>

                        <h3 class="h5 mt-4">AI revision proposal</h3>
                        <p class="small mb-2">Describe the desired change in plain language and select Generate proposal. With a configured AI service, Studio combines the saved source with relevant approved Automation Knowledge and places the proposed changes into the editors. Review the proposed changes, edit them if needed, then save and validate them.</p>
                        <p class="small mb-0">The configuration badge indicates whether an AI service is available. The safe local assistant supports creating starter Blueprints, while AI revisions require a configured service. Manual editing is available for authorised draft authors.</p>
                    </section>

                    <section class="tab-pane fade" id="studioHelpOpenTofu" role="tabpanel" aria-labelledby="studioHelpOpenTofuTab" tabindex="0">
                        <h3 class="h5">How the infrastructure definition fits together</h3>
                        <p class="small">OpenTofu provisions infrastructure from a controlled, reusable module. The Blueprint selects the module and specifies how its variables receive values. Later workflow steps can configure the resulting VM with Ansible and check that the service works.</p>
                        <dl class="row small mb-3">
                            <dt class="col-md-4">Workflow step name and key</dt><dd class="col-md-8">The heading, such as <em>Provision Ubuntu AWS VM</em>, is the step name in the Provisioning workflow JSON. The key, such as <code>provision_vm</code>, identifies that step for dependencies and output references. The sequence shows when it runs.</dd>
                            <dt class="col-md-4">Controlled module reference</dt><dd class="col-md-8"><code>aws/linux_vm · v1.0.0</code> is an example of the selected module and version. The description, provider, input contract and catalogue risk come from IntelliconOps' module catalogue. The risk rating describes the reusable module. Actual changes are assessed when a concrete plan is generated.</dd>
                            <dt class="col-md-4">Module source directory</dt><dd class="col-md-8">The repository directory containing the versioned <code>.tf</code> files. Authors edit Blueprint input mappings in Studio. Changes to the underlying OpenTofu module follow the controlled module development and review process.</dd>
                            <dt class="col-md-4">Declared module outputs</dt><dd class="col-md-8">Values the module makes available after apply, such as a resource ID, hostname or private IP. Later workflow steps can consume them. The Blueprint's output contract defines which outputs it exposes to other workflows.</dd>
                        </dl>

                        <h3 class="h5 mt-4">Reading and editing the input table</h3>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small">
                                <thead><tr><th scope="col">Column or control</th><th scope="col">Meaning</th></tr></thead>
                                <tbody>
                                    <tr><th scope="row">Module input</th><td>The variable accepted by the selected module, such as <code>instance_type</code> or <code>root_volume_gb</code>.</td></tr>
                                    <tr><th scope="row">Binding / value</th><td>How the module receives its input. Choose Text / binding for a string or expression, JSON value for numbers, booleans, arrays or objects, and Not supplied to omit an optional variable.</td></tr>
                                    <tr><th scope="row">Contract</th><td>Catalogue documentation describing the variable and whether the module requires it. Required values must be provided. Some inputs are controlled by platform or catalogue policy and remain read-only.</td></tr>
                                    <tr><th scope="row">Internal notes</th><td>Record why a binding or value was selected, or give colleagues guidance. Notes are saved with the reviewed Blueprint source and displayed to reviewers. They are excluded from module arguments and AI revision requests. Keep credentials and secrets out of notes.</td></tr>
                                </tbody>
                            </table>
                        </div>

                        <h3 class="h5 mt-4">Binding examples</h3>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-3">
                                <thead><tr><th scope="col">Type</th><th scope="col">Example</th><th scope="col">What happens when requested</th></tr></thead>
                                <tbody>
                                    <tr><td>Blueprint request input</td><td><code>@{{ blueprint.instance_type }}</code></td><td>Reads the corresponding request value. The Contracts tab defines its field and default. <code>@{{ inputs.instance_type }}</code> is the equivalent binding syntax.</td></tr>
                                    <tr><td>Platform binding</td><td><code>@{{ platform.cloud_account.key_name }}</code></td><td>Uses a value from the selected cloud account. Catalogue-controlled platform bindings are locked.</td></tr>
                                    <tr><td>Fixed text</td><td><code>ubuntu-24.04</code></td><td>Always supplies that string to the module.</td></tr>
                                    <tr><td>Fixed JSON value</td><td><code>64</code> or <code>false</code></td><td>Passes a number or boolean with its original type. JSON is also used for objects such as resource tags.</td></tr>
                                    <tr><td>Not supplied</td><td>Optional input</td><td>The module receives no value for that input and can use its own default if available.</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="alert alert-info small mb-0"><strong>Saved-plan review.</strong> Editing the table prepares the reusable Blueprint. During an authorised deployment, OpenTofu resolves the target-specific values, generates a saved plan and shows the proposed resource changes for separate approval before apply.</div>
                    </section>

                    <section class="tab-pane fade" id="studioHelpTabs" role="tabpanel" aria-labelledby="studioHelpTabsTab" tabindex="0">
                        <h3 class="h5">What each tab contains</h3>
                        <p class="small text-secondary">The available tabs and editing controls depend on your permissions, the Blueprint status and its history.</p>
                        <dl class="row small mb-0">
                            <dt class="col-md-3">Overview</dt><dd class="col-md-9">Catalogue label, category, description, icon, operational approval requirement and standard provider day-2 actions such as start, stop or restart.</dd>
                            <dt class="col-md-3">Origin</dt><dd class="col-md-9">When available, the original prompt and originating operation, VM or user. This is retained provenance for the source Blueprint.</dd>
                            <dt class="col-md-3">Contracts</dt><dd class="col-md-9">Input JSON Schema defines the request fields, their types and required values. Defaults supply initial values, UI hints organise the request form, and Output JSON Schema defines the stable values available to subsequent Workflows.</dd>
                            <dt class="col-md-3">OpenTofu</dt><dd class="col-md-9">Infrastructure module selection, ordered steps, input mappings, notes and declared module outputs. Use its structured draft controls to adjust bindings and values.</dd>
                            <dt class="col-md-3">Ansible</dt><dd class="col-md-9">Guest configuration playbooks embedded in the provisioning workflow. These editors update the matching Ansible step in the canonical workflow source.</dd>
                            <dt class="col-md-3">Provisioning workflow</dt><dd class="col-md-9">The ordered JSON definition of infrastructure provisioning, guest readiness, Ansible, health checks and other automation. It carries step names, keys, dependencies, input mappings, timeouts, retries and failure behaviour.</dd>
                            <dt class="col-md-3">Maintenance actions</dt><dd class="col-md-9">Versioned day-2 automation for changing or verifying an existing VM using the original Blueprint version and its execution inputs. The actions have their own workflow definitions and checksums.</dd>
                            <dt class="col-md-3">Changes</dt><dd class="col-md-9">Saved differences from the published base version and a detailed preview of any unsaved AI proposal. Review affected sections before saving and submitting.</dd>
                            <dt class="col-md-3">Validation</dt><dd class="col-md-9">History of validation runs, including revision, time, individual checks and error messages. Correct failing checks and validate the latest saved revision.</dd>
                            <dt class="col-md-3">AI provenance</dt><dd class="col-md-9">Where permitted, inspect captured generation requests, model and requester information, relevant knowledge, and request/output fingerprints. Access to captured requests is audited.</dd>
                            <dt class="col-md-3">Complete source</dt><dd class="col-md-9">The canonical Blueprint document, including metadata, contracts, defaults and workflow definitions. Use it to inspect how the individual editors fit together. Unsaved workflow changes and AI proposals are labelled as previews.</dd>
                        </dl>
                    </section>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close help</button>
            </div>
        </div>
    </div>
</div>
