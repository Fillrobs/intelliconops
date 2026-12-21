<div class="modal fade" id="automationKnowledgeHelp" tabindex="-1" aria-labelledby="automationKnowledgeHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div><div class="eyebrow">AUTOMATION KNOWLEDGE</div><h2 class="modal-title h4" id="automationKnowledgeHelpTitle">How this reference library affects AI plans</h2></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-primary"><strong>Plainly:</strong> these entries tell the LLM how IntelliconOps prefers an automation request to be planned. They are selected only when relevant and are never executed directly.</div>

                <h3 class="h5">What happens after a user submits a prompt?</h3>
                <ol>
                    <li class="mb-2">IntelliconOps considers only <strong>Approved</strong> entries whose provider and operating-system scope match the selected target.</li>
                    <li class="mb-2">It ranks them using words in the title, tags, content, and user prompt, then selects at most five.</li>
                    <li class="mb-2">The selected text is included in the LLM request as bounded <strong>retrieval-augmented generation (RAG) context</strong>.</li>
                    <li>The returned plan is still treated as untrusted and must pass IntelliconOps validation, risk classification, approval, and worker policy.</li>
                </ol>

                <h3 class="h5 mt-4">What belongs here?</h3>
                <ul>
                    <li>Approved package, configuration, diagnostic, verification, and rollback conventions.</li>
                    <li>Provider- or OS-specific guidance and known-good automation patterns.</li>
                    <li>Planning rules such as “a request for VM facts should produce a private operation artifact.”</li>
                </ul>

                <h3 class="h5 mt-4">What does not belong here?</h3>
                <ul>
                    <li>Passwords, tokens, private keys, customer data, or complete command output.</li>
                    <li>Rules that exist only in text but are not enforced by the application when security matters.</li>
                    <li>Large general manuals that make matching ambiguous.</li>
                </ul>

                <h3 class="h5 mt-4">Approval and scope</h3>
                <p class="mb-2">A new entry starts in <strong>Review required</strong> state and cannot be retrieved. Approval makes it eligible; it does not guarantee selection for every prompt.</p>
                <p class="mb-0">Choose <strong>All providers</strong> or <strong>All operating systems</strong> only when the guidance truly applies everywhere. Removing approval stops future retrieval immediately.</p>

                <div class="alert alert-warning small mt-4 mb-0"><strong>This is guidance, not an enforcement engine.</strong> The LLM can use it to propose the desired answer, but deterministic validators and workers decide what IntelliconOps is allowed to execute.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Back to planning guidance</button></div>
        </div>
    </div>
</div>
