import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const { RESERVATION_BROWSER_URL: base, RESERVATION_BROWSER_PASSWORD: password, RESERVATION_BROWSER_OUTPUT: output } = process.env;
assert.match(base ?? '', /^http:\/\/127\.0\.0\.1:\d+\/$/);
assert.ok(password && output, 'Run the workflow through start-dev.ps1 -BrowserTest.');
await mkdir(output, { recursive: true });
const pdf = join(dirname(fileURLToPath(import.meta.url)), '../fixtures/1700000000_fictional-agenda.pdf');
const browser = await chromium.launch({ channel: 'msedge', args: ['--lang=ms-MY'] });
const problems = [];

function monitor(page) {
    page.on('pageerror', error => problems.push(error.message));
    page.on('console', message => {
        if (/content security policy/i.test(message.text())) problems.push(message.text());
    });
    return page;
}

async function newPage(options = {}) {
    const context = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 1000 }, locale: 'ms-MY', ...options });
    return monitor(await context.newPage());
}

const url = route => base + (route ? '?page=' + route : '');
const addDays = (day, amount) => new Date(Date.parse(day + 'T00:00:00Z') + amount * 86400000).toISOString().slice(0, 10);
const screenshot = (page, name) => page.screenshot({ path: join(output, name + '.png'), fullPage: true });
const visible = selector => selector.waitFor({ state: 'visible' });

async function logIn(page, email, secret) {
    await page.goto(url('login'));
    await page.getByLabel('Emel', { exact: true }).fill(email);
    await page.getByLabel('Kata laluan', { exact: true }).fill(secret);
    await page.getByRole('button', { name: 'Log masuk', exact: true }).click();
    await visible(page.getByRole('heading', { name: 'Ringkasan', exact: true }));
}

async function confirm(page, label, cancel = false) {
    await page.getByRole('button', { name: label, exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Sahkan tindakan' });
    await visible(dialog);
    if (cancel) await dialog.getByRole('button', { name: 'Kembali' }).click();
    else await dialog.getByRole('button', { name: 'Teruskan' }).click();
    await dialog.waitFor({ state: 'hidden' });
}

async function checkLayout(page) {
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'Page overflows horizontally');
    assert.ok(await page.evaluate(() => document.styleSheets.length === 1), 'Application stylesheet did not load');
}

async function calendarReady(page) {
    await visible(page.locator('[data-calendar-content][aria-busy="false"]'));
}

async function seedSchedule(page, today) {
    const samples = [
        [0, 1, '08:30-10:00\n10:30-11:30', 'Penyelarasan perkhidmatan kaunter'],
        [0, 2, '09:00-10:15', 'Taklimat penyelarasan pejabat'],
        [1, 1, '09:00-10:30', 'Mesyuarat penyelarasan mingguan'],
        [2, 2, '14:00-16:00', 'Semakan jadual lawatan daerah'],
        [4, 2, '08:30-10:00', 'Perbincangan rekod pejabat'],
        [5, 1, '10:00-12:00', 'Taklimat unit pentadbiran'],
        [7, 1, '14:30-16:00', 'Sesi penyelarasan dalaman'],
        [9, 2, '09:00-11:00', 'Semakan proses permohonan'],
        [12, 1, '11:00-12:30', 'Mesyuarat logistik'],
        [15, 2, '15:00-16:30', 'Taklimat penyediaan laporan'],
        [18, 1, '09:30-11:00', 'Semakan dokumen urus setia'],
        [22, 2, '11:00-12:00', 'Penyelarasan pengurusan rekod'],
    ];
    for (let i = 0; i < 16; i++) samples.push([32 + i, 2, '09:00-10:00', 'Semakan kerja pejabat ' + (i + 1)]);
    for (const [offset, room_id, sessions, purpose] of samples) {
        const html = await (await page.request.get(url('admin-reservations'))).text();
        const csrf = html.match(/name="csrf_token" value="([a-f0-9]{64})"/)[1];
        const key = html.match(/name="submission_key" value="([a-f0-9]{64})"/)[1];
        const response = await page.request.post(url('admin-reservations'), { maxRedirects: 0, form: {
            csrf_token: csrf, submission_key: key, action: 'create', room_id, sessions, purpose,
            reservation_date: addDays(today, offset), applicant_name: 'Urus Setia Rekaan',
            applicant_email: 'urus-setia@example.test', applicant_department: 'Unit Pentadbiran',
        } });
        assert.equal(response.status(), 303, 'Fictional agenda setup failed');
    }
}

try {
    const guest = await newPage();
    const admin = await newPage();
    await guest.goto(url('overview'));
    assert.equal(guest.url(), url('login'));
    await checkLayout(guest);
    await screenshot(guest, '05-desktop-log-masuk');
    await logIn(admin, 'admin@example.test', password);
    await guest.goto(base);
    const today = await guest.locator('[data-calendar]').getAttribute('data-today');
    await seedSchedule(admin, today);

    await guest.reload();
    await calendarReady(guest);
    await checkLayout(guest);
    assert.equal(await guest.locator('.month-grid').count(), 1);
    await screenshot(guest, '01-desktop-kalendar-bulan');
    const calendarJson = await (await guest.request.get(url('calendar') + '&from=' + today + '&to=' + today)).json();
    assert.ok(calendarJson.length > 1);
    for (const item of calendarJson) assert.deepEqual(Object.keys(item).sort(), ['end_time', 'reservation_date', 'room', 'start_time']);
    assert.equal(await guest.getByText('Penyelarasan perkhidmatan kaunter').count(), 0);
    const period = await guest.locator('[data-period]').innerText();
    await guest.getByRole('button', { name: 'Tempoh seterusnya' }).click();
    await calendarReady(guest);
    assert.notEqual(await guest.locator('[data-period]').innerText(), period);
    await guest.getByRole('button', { name: 'Hari ini' }).click();
    await calendarReady(guest);
    await guest.getByRole('button', { name: 'Minggu', exact: true }).click();
    await calendarReady(guest);
    assert.equal(await guest.locator('.week-day').count(), 7);
    await screenshot(guest, '02-desktop-kalendar-minggu');
    await guest.getByRole('button', { name: 'Hari', exact: true }).click();
    await calendarReady(guest);
    await visible(guest.getByText('08:30–10:00', { exact: true }));
    await screenshot(guest, '03-desktop-garis-masa-harian');
    await guest.getByRole('combobox', { name: 'Tapis bilik' }).selectOption('1');
    assert.equal(await guest.locator('.room-row').count(), 1);
    await guest.getByRole('link', { name: 'Mohon tempahan bilik' }).click();
    const reservation = guest.locator('[data-reservation-form]');
    assert.equal(await reservation.locator('[name="reservation_date"]').inputValue(), today);
    assert.equal(await reservation.locator('[name="room_id"]').inputValue(), '1');
    assert.equal(await reservation.locator('textarea[name="sessions"]').count(), 0);
    const time = (page, row, field) => page.locator('[data-session-row]').nth(row).locator('[data-time="' + field + '"]');
    await time(guest, 0, 'start_time').fill('09:00');
    await time(guest, 0, 'end_time').fill('09:30');
    await visible(guest.getByText('Sekurang-kurangnya satu sesi bertindih', { exact: false }));
    await time(guest, 0, 'start_time').fill('13:00');
    await guest.getByRole('button', { name: 'Teruskan' }).click();
    const timeWarning = guest.locator('.field-warning');
    await visible(timeWarning.getByText('Masa tamat mesti selepas masa mula.', { exact: true }));
    assert.equal(await time(guest, 0, 'end_time').getAttribute('aria-invalid'), 'true');
    await time(guest, 0, 'end_time').fill('13:45');
    await timeWarning.waitFor({ state: 'hidden' });
    await guest.getByRole('button', { name: 'Tambah sesi' }).click();
    await guest.getByRole('button', { name: 'Buang sesi 2' }).click();
    assert.equal(await guest.locator('[data-session-row]').count(), 1);
    await guest.getByRole('button', { name: 'Tambah sesi' }).click();
    await time(guest, 1, 'start_time').fill('13:45');
    await time(guest, 1, 'end_time').fill('14:30');
    await visible(guest.getByText('Tiada pertindihan ditemui', { exact: false }));
    await screenshot(guest, '04-desktop-permohonan-sesi');
    await guest.getByRole('button', { name: 'Teruskan' }).click();
    await visible(guest.getByRole('heading', { name: 'Maklumat pemohon dan mesyuarat' }));
    await guest.getByLabel('Nama pemohon').fill('Nur Aina Rekaan');
    await guest.getByLabel('Emel pemohon').fill('aina@example.test');
    await guest.getByLabel('Jabatan').fill('Unit Khidmat Pengurusan');
    await guest.getByLabel('Tujuan mesyuarat').fill('Penyelarasan program komuniti');
    await guest.locator('input[type=file]').setInputFiles(pdf);
    await guest.getByRole('button', { name: 'Teruskan' }).click();
    await visible(guest.getByRole('heading', { name: 'Semak permohonan' }));
    assert.equal(await guest.locator('[data-review="sessions"]').innerText(), '13:00–13:45, 13:45–14:30');
    await screenshot(guest, '06-desktop-semak-permohonan');

    // Simulate an approval made while the applicant was reviewing the form.
    const html = await (await admin.request.get(url('admin-reservations'))).text();
    assert.equal((await admin.request.post(url('admin-reservations'), { maxRedirects: 0, form: {
        csrf_token: html.match(/name="csrf_token" value="([a-f0-9]{64})"/)[1],
        submission_key: html.match(/name="submission_key" value="([a-f0-9]{64})"/)[1],
        action: 'create', room_id: 1, reservation_date: today, sessions: '13:15-13:30',
        purpose: 'Taklimat rekaan baharu', applicant_name: 'Urus Setia', applicant_email: 'urus-setia@example.test',
    } })).status(), 303);
    await guest.getByRole('button', { name: 'Hantar permohonan' }).click();
    await visible(guest.getByRole('alert').getByText('Bilik telah ditempah', { exact: false }));
    assert.equal(await time(guest, 1, 'start_time').inputValue(), '13:45');
    await time(guest, 0, 'start_time').fill('12:30');
    await time(guest, 0, 'end_time').fill('13:15');
    await guest.getByRole('button', { name: 'Teruskan' }).click();
    assert.equal(await guest.getByLabel('Nama pemohon').inputValue(), 'Nur Aina Rekaan');
    assert.equal(await guest.getByLabel('Tujuan mesyuarat').inputValue(), 'Penyelarasan program komuniti');
    await visible(guest.getByText('Jika anda memilih fail sebelum ini', { exact: false }));
    await guest.locator('input[type=file]').setInputFiles(pdf);
    await guest.getByRole('button', { name: 'Teruskan' }).click();
    await guest.getByRole('button', { name: 'Hantar permohonan' }).click();
    await visible(guest.getByRole('status').getByText('Permohonan diterima', { exact: false }));
    await screenshot(guest, '06b-desktop-permohonan-dihantar');
    console.log('PASS public calendar, room timeline, filters, application wizard, attachment and server conflict recovery');

    const returningGuest = await newPage();
    await returningGuest.goto(base);
    await returningGuest.getByRole('link', { name: 'Semak Status', exact: true }).click();
    const lookupEmail = returningGuest.getByLabel('Emel pemohon');
    await returningGuest.getByRole('button', { name: 'Semak tempahan' }).click();
    const fieldWarning = returningGuest.locator('.field-warning');
    await visible(fieldWarning.getByText('Sila lengkapkan ruangan ini.', { exact: true }));
    assert.equal(await fieldWarning.locator('.field-warning-icon').evaluate(icon => getComputedStyle(icon).color), 'rgb(164, 44, 40)');
    assert.equal(await lookupEmail.getAttribute('aria-describedby'), 'field-validation-warning');
    assert.ok(await lookupEmail.evaluate(field => document.activeElement === field));
    assert.equal(await returningGuest.locator('.lookup-results').count(), 0);
    await screenshot(returningGuest, '06d-desktop-amaran-borang');
    await lookupEmail.fill('aina@example.test');
    await fieldWarning.waitFor({ state: 'hidden' });
    assert.equal(await lookupEmail.getAttribute('aria-invalid'), null);
    const github = returningGuest.getByRole('contentinfo').getByRole('link', { name: 'GitHub · @kemijaan' });
    assert.equal(await github.getAttribute('href'), 'https://github.com/kemijaan');
    assert.equal(await returningGuest.locator('.lookup-form input:not([type=hidden])').count(), 1);
    await returningGuest.getByRole('button', { name: 'Semak tempahan' }).click();
    const lookup = returningGuest.locator('.lookup-results');
    await visible(lookup.getByText('Menunggu pengesahan', { exact: true }));
    assert.equal(returningGuest.url(), url('status'));
    assert.deepEqual(await lookup.getByRole('columnheader').allTextContents(), ['Tarikh & masa sesi', 'Bilik', 'Status']);
    await visible(lookup.getByText('12:30–13:15, 13:45–14:30', { exact: true }));
    await visible(lookup.getByRole('cell', { name: 'Bilik Contoh A', exact: true }));
    assert.doesNotMatch(await lookup.innerText(), /Nur Aina|Penyelarasan program komuniti|fictional-agenda|aina@example\.test/);
    await screenshot(returningGuest, '06c-desktop-semak-status');
    await returningGuest.getByLabel('Emel pemohon').fill('tiada-rekod@example.test');
    await returningGuest.getByRole('button', { name: 'Semak tempahan' }).click();
    await visible(lookup.getByText('Tiada tempahan untuk dipaparkan.', { exact: false }));
    console.log('PASS public email-only lookup shows schedule, room and status');

    await admin.request.get(url('overview'));
    await admin.reload();
    await visible(admin.getByRole('heading', { name: 'Ringkasan', exact: true }));
    await checkLayout(admin);
    await screenshot(admin, '07-desktop-ringkasan-pentadbir');
    await admin.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Permohonan' }).click();
    await visible(admin.getByRole('heading', { name: 'Permohonan', exact: true }));
    await screenshot(admin, '08-desktop-permohonan-pentadbir');
    await confirm(admin, 'Luluskan', true);
    assert.equal(await admin.getByText('Penyelarasan program komuniti', { exact: true }).count(), 1);
    await admin.getByRole('link', { name: 'Lihat butiran tempahan', exact: false }).click();
    await visible(admin.getByRole('heading', { name: 'Penyelarasan program komuniti', exact: true }));
    await screenshot(admin, '09-desktop-butiran-tempahan');
    await confirm(admin, 'Luluskan tempahan');
    await visible(admin.getByRole('status').getByText('Tempahan telah diluluskan.'));
    const attachment = await admin.request.get(await admin.getByRole('link', { name: /fictional-agenda/ }).getAttribute('href'));
    assert.ok(attachment.ok());
    assert.match(attachment.headers()['content-disposition'], /^attachment;/);
    assert.equal((await guest.request.get(attachment.url(), { maxRedirects: 0 })).status(), 303);
    await admin.getByText('Edit butiran tempahan', { exact: true }).click();
    await admin.getByLabel('Tujuan mesyuarat').fill('Penyelarasan program komuniti dikemas kini');
    await confirm(admin, 'Simpan perubahan');
    await visible(admin.getByRole('heading', { name: 'Penyelarasan program komuniti dikemas kini', exact: true }));
    await admin.locator('summary').getByText('Batalkan tempahan', { exact: true }).click();
    await admin.getByLabel('Sebab pembatalan (pilihan)').fill('Jadual program disemak.');
    await confirm(admin, 'Batalkan tempahan');
    await visible(admin.locator('.badge-cancelled'));
    await confirm(admin, 'Buka semula permohonan');
    await visible(admin.locator('.badge-pending'));
    await admin.locator('summary').getByText('Tolak tempahan', { exact: true }).click();
    await confirm(admin, 'Tolak tempahan');
    await visible(admin.locator('.badge-rejected'));
    await confirm(admin, 'Buka semula permohonan');
    await visible(admin.locator('.badge-pending'));
    await confirm(admin, 'Luluskan tempahan');
    await visible(admin.locator('.badge-approved'));
    await confirm(admin, 'Padam tempahan');
    await visible(admin.locator('.badge-deleted'));
    await confirm(admin, 'Pulihkan tempahan');
    await visible(admin.getByText('Tempahan dipulihkan', { exact: true }));
    await admin.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Rekod Tempahan' }).click();
    await visible(admin.getByRole('heading', { name: 'Rekod Tempahan', exact: true }));
    await screenshot(admin, '10-desktop-rekod-tempahan');
    await admin.getByRole('link', { name: 'Halaman seterusnya' }).click();
    await visible(admin.getByText(/Halaman 2 daripada/));
    await admin.getByRole('searchbox', { name: 'Nama pemohon' }).fill('Nur Aina');
    await admin.getByRole('button', { name: 'Cari tempahan' }).click();
    await visible(admin.getByText('Penyelarasan program komuniti dikemas kini', { exact: true }));
    await admin.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Log Aktiviti' }).click();
    await visible(admin.getByRole('heading', { name: 'Log Aktiviti' }));
    await visible(admin.getByText('Tempahan dipulihkan', { exact: true }));
    await screenshot(admin, '11-desktop-log-aktiviti');
    await admin.getByRole('link', { name: 'Aktiviti terdahulu' }).click();
    await visible(admin.getByRole('link', { name: 'Aktiviti terkini' }));
    await admin.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Jadual Tempahan' }).click();
    await calendarReady(admin);
    await admin.getByRole('button', { name: 'Hari', exact: true }).click();
    await calendarReady(admin);
    await admin.getByRole('combobox', { name: 'Tapis bilik' }).selectOption('2');
    await admin.getByRole('link', { name: 'Cipta tempahan', exact: true }).click();
    const adminForm = admin.locator('[data-reservation-form]');
    await visible(adminForm);
    assert.equal(await adminForm.locator('[name=reservation_date]').inputValue(), today);
    assert.equal(await adminForm.locator('[name=room_id]').inputValue(), '2');
    await time(admin, 0, 'start_time').fill('14:00');
    await time(admin, 0, 'end_time').fill('15:00');
    await adminForm.getByLabel('Nama pemohon').fill('Penyelaras Rekaan');
    await adminForm.getByLabel('Emel pemohon').fill('penyelaras@example.test');
    await adminForm.getByLabel('Tujuan mesyuarat').fill('Tempahan oleh pejabat');
    await confirm(admin, 'Simpan dan luluskan');
    await visible(admin.getByRole('status').getByText('Tempahan diluluskan dan disimpan.'));
    console.log('PASS administrator review, confirmed transitions, editing, protected download, history search and pagination');

    await admin.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Akaun Pentadbir' }).click();
    await admin.locator('summary').getByText('Cipta akaun', { exact: true }).click();
    const create = admin.locator('form.account-form').first();
    await create.getByLabel('Nama', { exact: true }).fill('Pentadbir Rekaan Kedua');
    await create.getByLabel('Emel', { exact: true }).fill('kedua@example.test');
    await create.getByLabel('Kata laluan baharu', { exact: false }).first().fill('Kata laluan rekaan lama');
    await create.getByLabel('Sahkan kata laluan baharu').fill('Kata laluan rekaan lama');
    await create.getByRole('button', { name: 'Cipta akaun' }).click();
    const second = await newPage();
    await logIn(second, 'kedua@example.test', 'Kata laluan rekaan lama');
    const account = admin.locator('.account-row').filter({ hasText: 'kedua@example.test' });
    await account.locator('summary').first().click();
    await account.getByLabel('Nama', { exact: true }).fill('Pentadbir Rekaan Program');
    await account.getByRole('button', { name: 'Simpan butiran akaun' }).click();
    await visible(admin.getByText('Pentadbir Rekaan Program', { exact: true }));
    await screenshot(admin, '12-desktop-akaun-pentadbir');
    await account.locator('summary').first().click();
    await account.locator('summary').getByText('Tetapkan semula kata laluan').click();
    await account.getByLabel('Kata laluan semasa anda').fill(password);
    await confirm(admin, 'Jana kod penetapan semula');
    await visible(admin.getByRole('heading', { name: 'Kod Penetapan Semula', exact: true }));
    const resetCode = await admin.locator('code').innerText();
    await second.goto(url('overview'));
    assert.equal(second.url(), url('login'));
    await second.getByRole('link', { name: 'Gunakan kod penetapan semula' }).click();
    await screenshot(second, '13-desktop-tetapan-semula');
    await second.getByLabel('Kod penetapan semula').fill(resetCode);
    await second.getByLabel('Kata laluan baharu', { exact: false }).first().fill('Kata laluan rekaan baharu');
    await second.getByLabel('Sahkan kata laluan baharu').fill('Kata laluan rekaan baharu');
    await second.getByRole('button', { name: 'Simpan kata laluan baharu' }).click();
    await visible(second.getByText('Kata laluan berjaya ditetapkan semula.', { exact: false }));
    await logIn(second, 'kedua@example.test', 'Kata laluan rekaan baharu');
    await admin.getByRole('link', { name: 'Kembali ke akaun pentadbir' }).click();
    await account.locator('summary').first().click();
    await confirm(admin, 'Nyahaktifkan akaun');
    await visible(account.getByText('Tidak aktif', { exact: true }));
    await second.goto(url('accounts'));
    assert.equal(second.url(), url('login'));
    await account.locator('summary').first().click();
    await confirm(admin, 'Aktifkan akaun');
    await visible(account.getByText('Aktif', { exact: true }));
    await logIn(second, 'kedua@example.test', 'Kata laluan rekaan baharu');
    await second.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Akaun Pentadbir' }).click();
    await second.locator('summary').getByText('Tukar kata laluan saya', { exact: true }).click();
    const change = second.locator('form.account-form').nth(1);
    await change.getByLabel('Kata laluan semasa', { exact: true }).fill('Kata laluan rekaan baharu');
    await change.getByLabel('Kata laluan baharu', { exact: false }).first().fill('Kata laluan rekaan akhir');
    await change.getByLabel('Sahkan kata laluan baharu').fill('Kata laluan rekaan akhir');
    await change.getByRole('button', { name: 'Tukar kata laluan' }).click();
    await visible(second.getByRole('status').getByText('Perubahan berjaya disimpan.'));
    await second.getByRole('button', { name: 'Log keluar' }).click();
    await visible(second.getByRole('heading', { name: 'Log Masuk Pentadbir' }));
    await logIn(second, 'kedua@example.test', 'Kata laluan rekaan akhir');
    console.log('PASS administrator account creation, editing, reset, own-password change and session invalidation');

    const mobile = await newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
    await mobile.goto(base);
    await calendarReady(mobile);
    await checkLayout(mobile);
    await screenshot(mobile, '14-mudah-alih-kalendar');
    await mobile.locator('.date-button[aria-current="date"]').tap();
    await calendarReady(mobile);
    await visible(mobile.locator('.room-row').first());
    await screenshot(mobile, '15-mudah-alih-garis-masa');
    await mobile.getByRole('link', { name: 'Mohon tempahan bilik' }).tap();
    await visible(mobile.getByRole('heading', { name: 'Permohonan Baharu', exact: true }));
    await checkLayout(mobile);
    await screenshot(mobile, '16-mudah-alih-permohonan');
    await logIn(mobile, 'admin@example.test', password);
    await checkLayout(mobile);
    const meetingCell = mobile.locator('.reservation-table tbody tr td').first();
    assert.ok((await meetingCell.boundingBox()).width > 140, 'Mobile meeting title is squeezed into a narrow column');
    await screenshot(mobile, '17-mudah-alih-ringkasan');
    const menu = mobile.getByRole('button', { name: 'Menu' });
    await menu.tap();
    assert.equal(await menu.getAttribute('aria-expanded'), 'true');
    await mobile.getByRole('navigation', { name: 'Pentadbiran' }).getByRole('link', { name: 'Jadual Tempahan' }).tap();
    await calendarReady(mobile);
    await checkLayout(mobile);
    assert.equal(await mobile.getByRole('button', { name: 'Menu' }).getAttribute('aria-expanded'), 'false');
    await mobile.setViewportSize({ width: 320, height: 700 });
    await checkLayout(mobile);
    await mobile.goto(base);
    await mobile.getByRole('link', { name: 'Semak Status', exact: true }).tap();
    await mobile.getByLabel('Emel pemohon').fill('aina@example.test');
    await mobile.getByRole('button', { name: 'Semak tempahan' }).tap();
    await visible(mobile.locator('.lookup-results').getByText('Diluluskan', { exact: true }));
    await checkLayout(mobile);
    assert.deepEqual(problems, [], 'Client-side script or CSP errors');
    console.log('PASS responsive touch layout at 390 px and administrator calendar at 320 px');

    const basic = await newPage({ javaScriptEnabled: false });
    await basic.goto(url('reserve') + '&date=' + today + '&room=2');
    await basic.getByLabel('Nama pemohon').fill('Pemohon Tanpa Skrip');
    await basic.getByLabel('Emel pemohon').fill('tanpa-skrip@example.test');
    await basic.getByLabel('Tujuan mesyuarat').fill('Semakan borang tanpa JavaScript');
    await time(basic, 0, 'start_time').fill('18:00');
    await time(basic, 0, 'end_time').fill('18:15');
    await basic.getByRole('button', { name: 'Tambah sesi' }).click();
    await visible(time(basic, 1, 'start_time'));
    assert.equal(await basic.getByLabel('Nama pemohon').inputValue(), 'Pemohon Tanpa Skrip');
    await time(basic, 1, 'start_time').fill('18:15');
    await time(basic, 1, 'end_time').fill('18:30');
    await basic.getByRole('button', { name: 'Tambah sesi' }).click();
    await basic.getByRole('button', { name: 'Buang sesi 3', exact: true }).click();
    assert.equal(await basic.locator('[data-session-row]').count(), 2);
    await basic.getByRole('button', { name: 'Hantar permohonan' }).click();
    await visible(basic.getByRole('heading', { name: 'Permohonan Dihantar', exact: true }));
    console.log('PASS public multi-session form with JavaScript disabled');
} finally {
    await browser.close();
}
