// Bootstrap tooltips — enable everywhere
document.addEventListener('DOMContentLoaded', () => {
    const tooltips = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltips.forEach(el => new bootstrap.Tooltip(el));
});
