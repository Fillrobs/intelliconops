<div class="modal fade" id="knowledgeRetrievalHelp" tabindex="-1" aria-labelledby="knowledgeRetrievalHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div>
                    <div class="eyebrow">AUTOMATION KNOWLEDGE</div>
                    <h2 class="modal-title h4" id="knowledgeRetrievalHelpTitle">What is a retrieval record?</h2>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-primary">
                    <strong>Plainly:</strong> one retrieval record is the receipt for one knowledge search made while IntelliconOps was preparing an AI authoring request. It shows what guidance was considered and what was put into that request as reference material.
                </div>

                <h3 class="h5">What is a candidate?</h3>
                <p>A candidate is one approved section of knowledge whose words or approved aliases matched the request after access, validity, provider, and operating-system checks. It is a possible piece of reference material—not a Blueprint step, workflow action, or command.</p>
                <p class="mb-0"><strong>Candidates shown in the same record are not permanently grouped together.</strong> They appear together only because the same search found each of them. A later request can produce a different set.</p>

                <div class="card bg-light border-0 mt-4">
                    <div class="card-body">
                        <h3 class="h5">Why might three different rules appear together?</h3>
                        <p class="mb-2">Imagine a request about creating or changing an Azure Linux workload:</p>
                        <ul class="mb-2">
                            <li><strong>Ansible authoring safety rules</strong> can guide how configuration tasks are written safely.</li>
                            <li><strong>Azure OpenTofu workload golden path</strong> can guide how the Azure infrastructure is provisioned.</li>
                            <li><strong>Linux configuration and rollback standard</strong> can guide file changes, backups, and recovery.</li>
                        </ul>
                        <p class="mb-0">They cover different parts of the same possible job, so one search can consider all three. If a record says <strong>Provider: Any</strong> or <strong>OS: Any</strong>, that filter was not supplied and the search is broader. A provider- and OS-specific Blueprint or workflow request normally narrows the eligible set before ranking.</p>
                    </div>
                </div>

                <h3 class="h5 mt-4">What do rank and score mean?</h3>
                <p class="mb-2">IntelliconOps uses PostgreSQL full-text search to order the candidates by how strongly their words match this request. <strong>Rank 1</strong> is the strongest text match in this record, rank 2 is next, and so on.</p>
                <p class="mb-0">The score is the search engine's relative word-match value. It is <strong>not</strong> a percentage, confidence level, quality grade, safety priority, or instruction order. Compare scores only with other candidates in the same retrieval record.</p>

                <h3 class="h5 mt-4">What does Selected mean?</h3>
                <p class="mb-2"><strong>Selected</strong> means the chunk fitted within the result limit, per-source limit, and total context size. It was added to the bounded knowledge context returned to the calling authoring service. When a configured LLM is used, that context accompanies that one model request.</p>
                <p class="mb-0"><strong>Not selected</strong> means the chunk was eligible and ranked, but it did not fit those limits. It was not included in the final context.</p>

                <h3 class="h5 mt-4">When is the knowledge applied?</h3>
                <ol>
                    <li class="mb-2">A user asks IntelliconOps to draft or revise a Blueprint, compose a workflow, or propose an AI Day-2 operation.</li>
                    <li class="mb-2">IntelliconOps filters approved knowledge by the caller's access and the request's provider, operating system, and target scope, then ranks the matching chunks.</li>
                    <li class="mb-2">The selected chunks are supplied as untrusted reference guidance for that single authoring request. They do not edit an existing Blueprint or workflow by themselves.</li>
                    <li>The resulting proposal must still pass deterministic validation, review, approval, and worker policy before anything can run.</li>
                </ol>

                <p class="small text-secondary mb-0">Blueprint and workflow authoring use eligible global knowledge. AI Day-2 can additionally use authorised knowledge for the target VM group.</p>

                <h3 class="h5 mt-4">What else does the record retain?</h3>
                <p class="mb-2"><strong>Triggered by</strong> identifies the action that started the search, such as a particular Blueprint revision, workflow composition plan, or AI Day-2 target. It explains why the search happened; the candidates themselves still come from Automation Knowledge.</p>
                <p class="mb-0">The record also retains a keyed fingerprint instead of the raw prompt, the authorised scope, retriever and ontology versions, latency, selected chunk and source revisions, and integrity checksums. These details help reconstruct which evidence was available without storing the prompt text.</p>

                <h3 class="h5 mt-4">Why might evidence be unavailable later?</h3>
                <p class="mb-0">Access is checked again when you open a record. If a source is no longer approved or valid, you lose access to its group or original target, or its scope no longer applies, IntelliconOps hides the excerpt and sensitive matching details. The historical event remains visible without becoming another route to restricted knowledge.</p>

                <h3 class="h5 mt-4">What is this record not?</h3>
                <ul class="mb-0">
                    <li>It is not the model's chain of thought or an explanation of its internal reasoning.</li>
                    <li>It is not a copy of the raw user prompt.</li>
                    <li>It does not mean every candidate was selected; check each candidate's badge.</li>
                    <li>It is not permission for the model to change infrastructure.</li>
                    <li>It does not replace deterministic validation, review, approval, worker policy, or execution audit records.</li>
                </ul>

                <div class="alert alert-warning small mt-4 mb-0">
                    <strong>This explains evidence selection, not authority.</strong> Retrieved knowledge is untrusted reference context. The generated proposal must still pass the normal IntelliconOps controls before anything can run.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Back to retrieval records</button>
            </div>
        </div>
    </div>
</div>
