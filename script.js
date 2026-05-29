// ─────────────────────────────────────────────────────────────
//  script.js — BeautyVerify.ke
// ─────────────────────────────────────────────────────────────

// ── 1. Homepage: Verification form (index.html) ──────────────
const verifyForm = document.getElementById('verify-form');
if (verifyForm) {
    verifyForm.addEventListener('submit', (e) => {
        e.preventDefault();
        const code = document.getElementById('product-code').value.trim();
        if (!code) return;
        window.location.href = `verify.html?code=${encodeURIComponent(code)}`;
    });
}

// ── 2. Mobile Navigation (index.html) ────────────────────────
const menuToggle = document.getElementById('mobile-menu');
const navList    = document.getElementById('nav-list');
if (menuToggle && navList) {
    menuToggle.addEventListener('click', () => {
        navList.classList.toggle('active');
        menuToggle.classList.toggle('is-active');
    });
}

// ── 3. Verify page logic (verify.html) ───────────────────────
// Only runs if we're on the verify results page
if (document.getElementById('loading-state')) {
    const params = new URLSearchParams(window.location.search);
    const code   = params.get('code');

    window.addEventListener('DOMContentLoaded', () => {
        if (!code) {
            showError('No product code provided.', '');
            return;
        }
        verify(code);
    });

    async function verify(productCode) {
        document.getElementById('loading-state').style.display = 'block';
        document.getElementById('result-state').style.display  = 'none';

        try {
            const res  = await fetch(`verify.php?code=${encodeURIComponent(productCode)}`, { credentials: 'same-origin' });
            const data = await res.json();

            document.getElementById('loading-state').style.display = 'none';
            document.getElementById('reverify-section').style.display = 'block';

            if (data.found) {
                renderAuthentic({
                    name:         data.name,
                    unique_code:  productCode,
                    batch_number: data.batch_number,
                    mfg_date:     data.mfg_date,
                    exp_date:     data.exp_date,
                    description:  data.description,
                    ingredients:  data.ingredients,
                    is_expired:   data.expired,
                    verified_by:  'BeautyVerify Admin'
                }, productCode);
            } else {
                showError('This product code was not found in our registry. It may be counterfeit.', productCode);
            }
        } catch (e) {
            document.getElementById('loading-state').style.display = 'none';
            showError('Could not connect to the verification server. Please try again.', productCode);
        }
    }

    function renderAuthentic(p, code) {
        const isExpired = p.is_expired;
        const cls       = isExpired ? 'expired' : 'authentic';
        const icon      = isExpired ? '⚠️' : '✅';
        const heading   = isExpired ? 'Authentic — But Expired' : 'Authentic Product';
        const subtext   = isExpired
            ? 'This product is registered in our system but has passed its expiry date. Do not use.'
            : 'This product has been verified as genuine and is registered in the BeautyVerify.ke database.';

        const html = `
        <div class="result-card">
            <div class="result-header ${cls}">
                <div class="status-icon ${cls}">${icon}</div>
                <div class="status-text">
                    <h2 class="${cls}">${heading}</h2>
                    <p>${subtext}</p>
                    <div class="code-pill">🏷 ${esc(code)}</div>
                </div>
            </div>
            <div class="details-body">
                <div class="details-grid">
                    <div class="detail-item">
                        <div class="detail-label">Product Name</div>
                        <div class="detail-value">${esc(p.name)}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Unique Code</div>
                        <div class="detail-value mono">${esc(p.unique_code)}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Batch Number</div>
                        <div class="detail-value">${esc(p.batch_number || 'N/A')}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Manufacture Date</div>
                        <div class="detail-value">${formatDate(p.mfg_date)}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Expiry Date</div>
                        <div class="detail-value" style="color:${isExpired ? 'var(--rose-dk)' : 'inherit'}">${formatDate(p.exp_date)} ${isExpired ? '⚠️' : ''}</div>
                    </div>
                    <div class="detail-item">
                        <div class="detail-label">Verified By</div>
                        <div class="detail-value">${esc(p.verified_by || 'BeautyVerify Admin')}</div>
                    </div>
                </div>
                ${p.description ? `<hr class="divider"><div class="text-block"><h4>Description</h4><p>${esc(p.description)}</p></div>` : ''}
                ${p.ingredients ? `<div class="text-block"><h4>Ingredients</h4><p>${esc(p.ingredients)}</p></div>` : ''}
            </div>
            <div class="result-actions">
                <a href="index.html" class="btn-solid">← Back to Home</a>
                <button class="btn-outline" onclick="window.print()">🖨 Print Result</button>
            </div>
        </div>`;

        const rs = document.getElementById('result-state');
        rs.innerHTML = html;
        rs.style.display = 'block';
    }

    function showError(message, code) {
        const html = `
        <div class="result-card">
            <div class="result-header counterfeit">
                <div class="status-icon counterfeit">🚫</div>
                <div class="status-text">
                    <h2 class="counterfeit">Not Verified</h2>
                    <p>${esc(message)}</p>
                    ${code ? `<div class="code-pill">🏷 ${esc(code)}</div>` : ''}
                </div>
            </div>
            <div class="details-body">
                <div class="warning-box">
                    <h4>⚠️ What you should do</h4>
                    <ul>
                        <li>Stop using the product immediately</li>
                        <li>Do not return it to the seller without reporting</li>
                        <li>Report to ACA Kenya: +254 (0)20 655 0550</li>
                        <li>Email: info@aca.go.ke or visit www.aca.go.ke</li>
                        <li>Keep the product as evidence for authorities</li>
                    </ul>
                </div>
            </div>
            <div class="result-actions">
                <a href="index.html" class="btn-solid">← Back to Home</a>
                <a href="https://www.aca.go.ke" target="_blank" class="btn-outline">Report to ACA</a>
            </div>
        </div>`;

        const rs = document.getElementById('result-state');
        rs.innerHTML = html;
        rs.style.display = 'block';
    }

    function verifyNew() {
        const code = document.getElementById('new-code').value.trim();
        if (!code) return;
        window.location.href = `verify.html?code=${encodeURIComponent(code)}`;
    }

    document.getElementById('new-code')?.addEventListener('keydown', e => {
        if (e.key === 'Enter') verifyNew();
    });

    function formatDate(d) {
        if (!d) return 'N/A';
        return new Date(d).toLocaleDateString('en-KE', { day: '2-digit', month: 'long', year: 'numeric' });
    }

    function esc(str) {
        const el = document.createElement('div');
        el.textContent = str || '';
        return el.innerHTML;
    }
}