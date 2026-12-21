{{-- Reusable webhook help modal --}}
<div class="modal fade" id="helpWebhookModal" tabindex="-1" aria-labelledby="helpWebhookLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpWebhookLabel"><i class="bi bi-send me-2"></i>About webhooks</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>A <strong>webhook</strong> lets IntelliconOps push real-time event notifications to an external system — your monitoring tool, chat platform, CI/CD pipeline, or custom automation.</p>

                <p class="fw-semibold mt-3">Why use webhooks?</p>
                <ul class="small">
                    <li><strong>No polling.</strong> Your system receives events the moment they happen — no need to periodically check the API.</li>
                    <li><strong>Automation.</strong> Trigger downstream workflows: update a CMDB on <code>vm.created</code>, page on-call on <code>job.failed</code>, or renew certificates on <code>lease.expiring</code>.</li>
                    <li><strong>Audit integration.</strong> Pipe events into your SIEM, Slack channel, or Teams notification feed.</li>
                    <li><strong>Verified delivery.</strong> Every payload is signed with HMAC-SHA256 so your receiver can verify it came from IntelliconOps and wasn't tampered with.</li>
                </ul>

                <p class="fw-semibold mt-3">Example: Slack notification on job failure</p>
                <ol class="small">
                    <li>Create a Slack incoming webhook URL (or use a middleware like Zapier).</li>
                    <li>In IntelliconOps, add a webhook with: URL = your Slack endpoint, events = <code>job.failed</code>, and a shared secret.</li>
                    <li>When any provisioning job fails, IntelliconOps POSTs a signed JSON payload to your endpoint.</li>
                    <li>Your receiver validates the <code>X-IntelliconOps-Signature</code> header and posts a message to your team's Slack channel.</li>
                </ol>

                <p class="fw-semibold mt-3">Payload structure</p>
                <pre class="bg-dark text-light p-3 rounded small"><code>POST /your-endpoint
Content-Type: application/json
X-IntelliconOps-Signature: sha256=&lt;hex&gt;
X-IntelliconOps-Event: job.failed
X-IntelliconOps-Delivery-Id: 01JABCDE...

{
  "event": "job.failed",
  "timestamp": "2026-08-01T14:30:00.000Z",
  "id": "01JABCDEFGHIJKLMNOPQRSTUVWX",
  "data": {
    "job_id": 42,
    "vm_name": "web-01",
    "action": "create",
    "error": "SKU not available in region"
  }
}</code></pre>

                <p class="fw-semibold mt-3">Verifying signatures</p>
                <pre class="bg-dark text-light p-3 rounded small"><code># Python
import hmac, hashlib
body = request.body
expected = 'sha256=' + hmac.new(
    secret.encode(), body, hashlib.sha256
).hexdigest()
if not hmac.compare_digest(expected, request.headers['X-IntelliconOps-Signature']):
    abort(401)</code></pre>

                <p class="small text-secondary mb-0">Failed deliveries are retried up to 2 times for server errors (5xx) and network failures. The full delivery log is visible on each webhook's detail page.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
