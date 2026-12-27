<script>
window.loadBlueprintModuleSource = async (url, container) => {
    container.textContent = 'Loading controlled module source…';
    const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
    const data = await response.json();
    if (!response.ok || !Array.isArray(data.files)) {
        throw new Error(data.message || 'The controlled module source is unavailable.');
    }
    container.replaceChildren();
    const digest = document.createElement('p');
    digest.className = 'small text-break mb-2';
    digest.textContent = `Verified source SHA-256: ${data.checksum}`;
    container.append(digest);
    for (const file of data.files) {
        const detail = document.createElement('details');
        detail.className = 'border rounded mb-2';
        const summary = document.createElement('summary');
        summary.className = 'p-2 small font-monospace';
        summary.textContent = file.path;
        const checksum = document.createElement('p');
        checksum.className = 'px-2 mb-1 small text-secondary text-break';
        checksum.textContent = `SHA-256: ${file.sha256}`;
        const source = document.createElement('pre');
        source.className = 'bg-light border-top p-3 mb-0 small overflow-auto';
        source.style.maxHeight = '28rem';
        source.textContent = file.content;
        detail.append(summary, checksum, source);
        container.append(detail);
    }
    return data;
};

document.querySelectorAll('[data-reviewed-module-source]').forEach(browser => {
    browser.addEventListener('toggle', async () => {
        if (!browser.open || browser.dataset.loaded === 'true') return;
        browser.dataset.loaded = 'true';
        const content = browser.querySelector('[data-source-content]');
        try {
            await window.loadBlueprintModuleSource(browser.dataset.reviewedModuleSource, content);
        } catch (error) {
            content.textContent = error.message;
            browser.dataset.loaded = 'false';
        }
    });
});
</script>
