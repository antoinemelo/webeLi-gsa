const { createRequire } = require('node:module');
const { execFileSync } = require('node:child_process');
const { mkdtempSync, rmSync, existsSync, readFileSync, writeFileSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
// Resolve the runner installed by npx without adding Node to the application.
const { test, expect } = createRequire(process.argv[1])('playwright/test');

if (existsSync('/usr/bin/chromium')) {
  test.use({ launchOptions: { executablePath: '/usr/bin/chromium' } });
}

async function headerLink(page, name) {
  await page.waitForLoadState('domcontentloaded');
  const menu = page.getByRole('button', { name: 'Menu', exact: true });
  if (await menu.isVisible() && await menu.getAttribute('aria-expanded') === 'false') await menu.click();
  await page.getByRole('link', { name, exact: true }).click();
}

async function expectSiteTools(page, available) {
  for (const target of ['roles', 'updates']) {
    await expect(page.locator('#tools a[href^="?page='+target+'"]')).toHaveCount(available ? 1 : 0);
  }
}

async function actorsTab(page, name) {
  if (!await page.locator('.actor-tabs').isVisible()) {
    await page.getByRole('link', { name: 'Acteurs économiques' }).click();
  }
  await page.locator('.actor-tabs').getByRole('link', { name, exact: true }).click();
}

test('serveur, activation, connexion et administration', async ({ page, request }) => {
  test.setTimeout(300000);
  page.setDefaultTimeout(8000);
  const directory = mkdtempSync(join(tmpdir(), 'msa-site-'));
  const port = process.env.MSA_TEST_PORT || '18091';
  const url = 'http://127.0.0.1:' + port + '/';
  const env = { ...process.env, MSA_PORT: port, MSA_STORAGE_DIR: directory, MSA_MAIL_TEST: '1' };
  const run = command => execFileSync(join(__dirname, '..', 'server', command + '.sh'), { env, encoding: 'utf8' });
  const email = 'test@example.invalid';
  const password = 'Début!42';
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    expect(run('status')).toContain('GSA actif');
    expect(run('start')).toContain('déjà accessible');
    for (const path of ['.git/config', 'app/index.php', 'storage/msa.sqlite', 'bin/activation.php']) {
      expect((await request.get(url + path)).status()).toBe(404);
    }
    const blocked = await request.post(url, { form: { action: 'install' } });
    expect(blocked.status()).toBe(403);

    const link = name => page.getByRole('link', { name, exact: true });
    const button = name => page.getByRole('button', { name, exact: true });
    async function openProfile() {
      await expect(page.locator('#tools button[title="Se déconnecter"]')).toHaveCount(1);
      await headerLink(page, 'Mon profil');
      await expect(page.getByRole('heading', { name: 'Mon profil' })).toBeVisible();
      const logout = button('Se déconnecter');
      await expect(logout).toBeInViewport();
      await expect(logout.locator('.app-icon')).toBeVisible();
    }
    async function checkLayout(name) {
      await page.waitForLoadState('load');
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      const projectRows = await page.locator('.project-list li').evaluateAll(rows => rows.map(row =>
        ['a span', 'small', 'button'].map(selector => row.querySelector(selector).getBoundingClientRect().toJSON())));
      for (const [title, counts, action] of projectRows) {
        expect(Math.abs(title.y + title.height / 2 - counts.y - counts.height / 2)).toBeLessThan(1);
        expect(title.x + title.width).toBeLessThanOrEqual(counts.x);
        expect(counts.x + counts.width).toBeLessThanOrEqual(action.x);
      }
      await page.screenshot({ path: test.info().outputPath(name + '.png') });
    }
    await page.setViewportSize({ width: 360, height: 720 });
    await page.goto(url);
    await expect(page.getByRole('heading')).toHaveText('Créer mon accès');
    await expect(page.getByLabel('Mot de passe')).toHaveAttribute('minlength', '8');
    await checkLayout('activation');
    await page.getByLabel('Code d’activation').fill('incorrect');
    await page.getByLabel('Adresse courriel').fill(email);
    await page.getByLabel('Mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page.getByRole('alert')).toContainText('invalide');
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Mot de passe').fill(password);
    await page.getByRole('button', { name: 'Créer mon compte' }).click();
    await expect(page.getByRole('heading')).toHaveText('Mes activités');
    await expectSiteTools(page,true);
    await checkLayout('projets-vide');
    await headerLink(page, 'Mises à jour');
    await expect(page.getByRole('heading')).toHaveText('Mises à jour');
    await expectSiteTools(page,false);
    expect(existsSync(join(directory, 'activation'))).toBe(false);
    await checkLayout('admin-mobile');
    await openProfile();
    await expectSiteTools(page,false);
    await expect(page.getByText("Si aucun mot de passe n'est précisé, l'actuel est conservé.",{exact:true})).toBeVisible();
    await checkLayout('profil-mobile');
    await page.getByLabel('Nouveau mot de passe').fill('x');
    await button('Se déconnecter').click();
    await expect(page.getByRole('heading')).toHaveText('Connexion');
    await checkLayout('connexion');
    await page.getByLabel('Adresse courriel').fill(email);
    await page.getByLabel('Mot de passe').fill(password);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.setViewportSize({ width: 1280, height: 800 });
    await headerLink(page, 'Mises à jour');
    await expect(page.getByText('Test local')).toBeVisible();
    await checkLayout('admin');
    const csrf = await page.locator('input[name=csrf]').first().inputValue();
    expect((await page.request.post(url, { form: { action: 'install', csrf, id: 'fake' } })).status()).toBe(403);
    if (process.env.MSA_TEST_OFFLINE === '0') {
      await page.getByRole('button', { name: 'Vérifier les mises à jour' }).click();
      await expect(page.getByRole('status')).toBeVisible({ timeout: 22000 });
      console.log(await page.getByRole('status').innerText());
      await checkLayout('github');
    }
    const data = {
      admin: { name: 'Alex', username: 'alex', email }, name: 'Sortie de classe', fee: 450,
      participants: [
        { name: 'Lou', email: 'lou@example.invalid', received: 200 },
        { name: 'Sam', email: 'sam@example.invalid', received: 450 },
        { name: 'Noa', email: 'noa@example.invalid' }
      ],
      budget: { Transport: 800, Logement: 1600, 'Repas': 500 },
      expenses: [{ budget: 'Logement', label: 'Acompte de réservation', amount: 200 }]
    };
    const cwd = join(__dirname, '..');
    execFileSync('php', ['bin/import-project.php'], { cwd, env, input: JSON.stringify(data) });
    await page.goto(url);
    await expect(page.getByRole('heading', { name: data.name })).toBeVisible();
    await expect(page.locator('.cash')).toContainText('Liquidités disponibles');
    await expect(page.locator('.cash h2')).toHaveText("450.-");
    await checkLayout('projet');
    await page.setViewportSize({ width: 360, height: 760 });
    await checkLayout('projet-mobile');
    const search = page.getByRole('searchbox');
    await search.fill('reservation');
    await search.press('Enter');
    await expect(page.locator('#movements .row')).toHaveCount(1);
    await expect(page.locator('#movements .row')).toContainText('Acompte');
    await expect(page.locator('.cash h2')).toHaveText("450.-");
    await search.fill('aucunelibelle');
    await page.getByRole('button', { name: 'Rechercher' }).click();
    await expect(page.getByText('Aucun mouvement trouvé')).toBeVisible();
    await page.getByRole('link', { name: 'Effacer' }).click();
    await expect(page.locator('#movements .row')).toHaveCount(3);
    await headerLink(page, 'Configuration du projet');
    await expect(page.getByLabel('Devise de base')).toBeDisabled();
    await page.getByRole('checkbox', { name: 'USD' }).check();
    await page.getByRole('button', { name: 'Enregistrer la configuration' }).click();
    await expect(page.getByRole('checkbox', { name: 'USD' })).toBeChecked();
    await checkLayout('devises');
    await page.locator('.back').click();
    await actorsTab(page, 'Participants');
    await expect(page).toHaveURL(/page=debitors/);
    const headers = page.getByRole('columnheader');
    const debtorNameLinks = page.locator('.debitors tbody th a:not(.pencil)');
    await expect(headers).toHaveText(['Participant', 'Encaissé', 'Participation', 'Dû', 'Échu']);
    await expect(page.locator('.budget-hint')).toHaveText('Sélectionner Dû ou Échu pour un encaissement, Participation pour une facture.');
    await expect(page.locator('.debitors tbody td:first-of-type a')).toHaveCount(0);
    await expect(debtorNameLinks.filter({hasText:'Lou'})).toHaveAttribute('href', /page=debitors&person=\d+&detail=due/);
    await expect(page.getByRole('link', { name: 'Encaisser pour Lou' })).toHaveText("250");
    await expect(page.getByRole('link', { name: 'Encaisser pour Noa' })).toHaveText("450");
    await expect(page.getByRole('link', { name: 'Encaisser pour Sam' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: '+ Ajouter' })).toHaveCount(0);
    await expect(page.locator('main')).not.toContainText(/@|CHF|reçus/);
    await expect(page.locator('tbody tr').filter({ hasText: 'Lou' }).locator('td')).toHaveText(["200", "450", "250", "0"]);
    await expect(page.locator('th[aria-sort="descending"]')).toHaveText('Échu');
    await expect(page.locator('tbody tr').filter({hasText:'Sam'})).toHaveCount(0);
    await expect(page.locator('tfoot td')).toHaveText(["200","900","700","0"]);
    await page.getByRole('searchbox').fill('sam');
    await button('Rechercher').click();
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await expect(page.locator('tbody th')).toHaveText('Sam');
    await link('Effacer').click();
    const showAllParties = page.getByRole('button',{name:/Fiches sans montant dû/});
    await showAllParties.click();
    await expect(page.locator('tbody tr').filter({ hasText: 'Sam' }).locator('td')).toHaveText(["450", "450", "0", "0"]);
    await expect(page.locator('tfoot td')).toHaveText(["650", "1'350", "700", "0"]);
    await checkLayout('participants');
    await button('Modifier les participants').click();
    const samReceipt = link('Encaissements de Sam');
    await expect(samReceipt).toHaveAttribute('href', '?p=1&page=receive&doc=2&edit=1&from=ops');
    const dialog = page.getByRole('dialog', {name:'Modifier l’encaissement'});
    await page.waitForLoadState('load');
    await samReceipt.click();
    await expect(dialog).toBeVisible();
    await expect(page).toHaveURL(/page=debitors&edit=1/);
    await expect(page.getByLabel('Montant',{exact:true})).toHaveValue('450');
    await checkLayout('correction-encaissement');
    await button('Ouvrir le calendrier').click();
    await expect(page.getByRole('dialog', {name:'Calendrier'})).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByLabel('Montant',{exact:true}).fill('451');
    await button('Enregistrer la modification').click();
    await expect(dialog.locator('.payment-gap')).toContainText('Excédent');
    await page.getByLabel('Montant',{exact:true}).fill('445');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(dialog).toBeHidden();
    await expect(samReceipt).toHaveText("445");
    await expect(page.locator('tfoot td')).toHaveText(["645", "1'350", "705", "0"]);
    await expect(samReceipt).toBeFocused();
    await samReceipt.click();
    await expect(page.getByLabel('Montant',{exact:true})).toHaveValue('445');
    await page.getByLabel('Montant',{exact:true}).fill('450');
    await button('Enregistrer la modification').click();
    await expect(samReceipt).toHaveText("450");
    await expect(page).toHaveURL(/page=debitors&edit=1/);
    await button('Modifier les participants').click();
    await page.getByRole('link', { name: 'Encaisser pour Lou' }).click();
    await expect(page.getByLabel('Montant', { exact: true })).toHaveValue('250');
    await expect(page.locator('[name=match]')).toHaveValue('none');
    await page.locator('[name=match]').selectOption('1');
    await page.getByRole('button', { name: 'Enregistrer l’encaissement' }).click();
    await expect(page).toHaveURL(/page=debitors/);
    await expect(page.locator('tbody tr').filter({hasText:'Lou'}).locator('td')).toHaveText(["450","450","0","0"]);
    await link('Aperçu').click();
    await expect(page.locator('.cash h2')).toHaveText("700.-");
    await expect(page.locator('nav a span')).toHaveText(['Acteurs économiques', 'Opérations', 'Documents', 'Partage']);
    await expect(link('Opérations')).toHaveAttribute('href', '?p=1&page=ops');
    await expect(page.locator('nav .actors-icon, nav a i[aria-hidden="true"]')).toHaveCount(4);
    await expect(page.locator('header .project-glyph')).toBeVisible();
    await page.locator('.metrics a').filter({hasText: 'Budget restant'}).click();
    await expect(page).toHaveURL(/page=documents&report=budget/);
    await expect(page.locator('nav [aria-current]')).toHaveText('Documents');
    await expect(headers).toHaveText(['Poste', 'Dépenses', 'Devis', 'Budget', 'Solde']);
    await expect(page.locator('main')).not.toContainText('CHF',{useInnerText:true});
    await expect(page.locator('tbody tr').filter({ hasText: 'Logement' }).locator('td')).toHaveText(["200", "0", "1'600", "1'400"]);
    await expect(page.locator('tfoot td')).toHaveText(["200", "0", "2'900", "2'700"]);
    await checkLayout('budget');
    await page.getByRole('link', { name: 'Ajouter une dépense pour Transport' }).click();
    await page.getByLabel('Libellé').fill('Bus');
    await page.getByLabel('Montant').fill('10,50');
    await page.getByLabel('Devise').selectOption('USD');
    await expect(page.getByText(/Conversion de USD en CHF/)).toBeVisible();
    await page.getByLabel('Devise').selectOption('EUR');
    await checkLayout('euros');
    // Browsing, searching and receiving in the base currency need no downloads.
    execFileSync('php', ['-r', `
      require 'bootstrap.php'; require 'app/Rates.php';
      $db = new PDO("sqlite:$storage/msa.sqlite");
      $rates = new Rates($db);
      if ($db->query('SELECT COUNT(*) FROM fx_attempts')->fetchColumn() !== 0) exit(1);
      $date = (new DateTimeImmutable(Rates::today()))->format('d.m.Y');
      $rates->import("<wechselkurse><datum>$date</datum><gueltigkeit>$date</gueltigkeit>" .
        '<devise code="eur"><waehrung>1 EUR</waehrung><kurs>0.95</kurs></devise><devise code="usd"><waehrung>1 USD</waehrung><kurs>0.80</kurs></devise></wechselkurse>', Rates::today());
    `], { cwd, env });
    await page.getByRole('button', { name: 'Enregistrer la dépense' }).click();
    await expect(page).toHaveURL(/page=documents&report=budget/);
    await link('Aperçu').click();
    await expect(page.locator('.cash h2')).toHaveText("690.-");
    await page.locator('.movement summary').first().click();
    await expect(page.getByText(/10.50 EUR/)).toBeVisible();
    await actorsTab(page, 'Prestataires');
    await expect(page).toHaveURL(/page=creditors/);
    await expect(page.getByRole('link', { name: '+ Ajouter' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Modifier les prestataires' }).click();
    await page.getByRole('link', { name: '+ Ajouter' }).click();
    await page.getByLabel('Entreprise').fill('Auberge du lac');
    await page.getByLabel('Informations sur les documents').fill('Rue du Lac 1\nGenève');
    await page.getByLabel('Notes et commentaires').fill('Note interne auberge\nNe pas imprimer');
    await page.getByLabel('Poste du budget').selectOption({ label: 'Logement' });
    await page.getByRole('button', { name: 'Enregistrer le prestataire' }).click();
    await expect(page.locator('tbody tr')).toHaveCount(0);
    await showAllParties.click();
    await expect(page.locator('tbody td')).toHaveText(["0", '—', '—', '—']);
    await page.getByRole('button', { name: 'Modifier les prestataires' }).click();
    await expect(page.locator('tbody th a.line-name')).toHaveText('AUBERGE DU LAC');
    await expect(page.locator('tbody td:first-of-type a')).toHaveCount(0);
    await page.getByRole('link', { name: 'Verser à AUBERGE DU LAC' }).click();
    await page.getByLabel('Montant', { exact: true }).fill('100');
    await page.getByLabel('Acompte').check();
    await page.getByRole('button', { name: 'Enregistrer la dépense' }).click();
    await expect(page).toHaveURL(/page=creditors/);
    await expect(page.locator('tbody td')).toHaveText(["100", '—', '—', '—']);
    await link('Aperçu').click();
    await expect(page.locator('.cash h2')).toHaveText("590.-");
    await actorsTab(page, 'Prestataires');
    await expect(page.locator('tbody tr')).toHaveCount(0);
    await showAllParties.click();
    await expect(page.locator('tbody td')).toHaveText(["100", '—', '—', '—']);
    await expect(headers).toHaveText(['Prestataire', 'Versé', 'Facturé', 'Dû', 'Échu']);
    await checkLayout('prestataires');
    const editSuppliers = page.getByRole('button', { name: 'Modifier les prestataires' });
    const pencil = page.getByRole('link', { name: 'Modifier AUBERGE DU LAC' });
    await expect(pencil).toHaveCount(0);
    await editSuppliers.click();
    await expect(pencil).toBeVisible();
    await checkLayout('crayons');
    await pencil.click();
    await expect(page.getByLabel('Informations sur les documents')).toHaveValue('Rue du Lac 1\nGenève');
    await expect(page.getByLabel('Notes et commentaires')).toHaveValue('Note interne auberge\nNe pas imprimer');
    await checkLayout('fiche-prestataire');
    await expect(page.getByText(/Retrait impossible/)).toBeVisible();
    await page.locator('.back').click();
    await editSuppliers.click();
    await expect(pencil).toHaveCount(0);
    await expect(page.getByRole('link', { name: '+ Ajouter' })).toHaveCount(0);
    await search.fill('auberge');
    await search.press('Enter');
    await page.getByRole('link', { name: 'Factures de AUBERGE DU LAC' }).click();
    await page.getByLabel('Montant facturé').fill('1500');
    await page.getByLabel('Libellé').fill('Séjour');
    await page.getByRole('button', { name: 'Enregistrer la facture' }).click();
    await expect(page.locator('tbody td')).toHaveText(["100", "1'500", "1'500", "0"]);
    await expect(search).toHaveValue('auberge');
    await page.getByRole('link', { name: 'Aperçu' }).click();
    await search.fill('auberge acompte');
    await search.press('Enter');
    await expect(page.locator('#movements .row')).toHaveCount(1);
    await checkLayout('recherche');
    async function openBudget() {
      await expect(page.locator('nav').getByRole('link', {name:'Budget'})).toHaveCount(0);
      await link('Documents').click();
      await link('Budget').click();
      await expect(page).toHaveURL(/page=documents&report=budget/);
      await expect(page.locator('nav [aria-current]')).toHaveText('Documents');
    }
    await openBudget();
    await link('Devis pour Logement').click();
    await page.getByRole('combobox', {name:'Prestataire'}).selectOption({ label: 'AUBERGE DU LAC' });
    await expect(page.getByLabel('Poste du budget')).toHaveValue('2');
    await page.getByLabel('Montant devisé').fill('1200');
    await page.getByLabel('Libellé').fill('Demi-pension');
    await page.getByText('Accepté', {exact:true}).click();
    await checkLayout('devis');
    await button('Enregistrer le devis').click();
    await expect(page.locator('tfoot td').nth(1)).toHaveText("1'200");
    await link('Devis pour Logement').click();
    await page.getByRole('combobox', {name:'Prestataire'}).selectOption({ label: 'AUBERGE DU LAC' });
    await page.getByLabel('Montant devisé').fill('2500');
    await page.getByLabel('Libellé').fill('Autre offre');
    await page.getByText('Refusé', {exact:true}).click();
    await button('Enregistrer le devis').click();
    await button('Modifier le budget').click();
    await link('Devis pour Logement').click();
    await expect(page.locator('.document')).toHaveCount(2);
    await expect(page.getByRole('img',{name:'Refusé'})).toHaveCSS('color','rgb(197, 53, 50)');
    await expect(page.getByRole('img',{name:'Accepté'})).toHaveCSS('color','rgb(0, 133, 114)');
    await expect(page.locator('.op-file')).toHaveCount(0);
    await checkLayout('historique');
    await openBudget();
    await expect(page.locator('tbody tr').filter({hasText:'Logement'}).locator('td')).toHaveText(["300", "1'200", "1'600", "200"]);
    await actorsTab(page, 'Prestataires');
    await link('Factures de AUBERGE DU LAC').click();
    await expect(page.locator('.doc-summary')).toContainText("1'200.-");
    await expect(page.getByLabel('Libellé')).toHaveValue('');
    await page.getByLabel('Montant facturé').fill('200');
    await page.getByLabel('Libellé').fill('Taxe');
    await page.getByLabel('Échéance').fill('2025-01-01');
    await button('Enregistrer la facture').click();
    await expect(page.locator('tbody td')).toHaveText(["100", "1'700", "1'700", "200"]);
    await checkLayout('echeances');
    await expect(page.locator('tbody th a.line-name')).toHaveText('AUBERGE DU LAC');
    await expect(page.locator('tbody td:first-of-type a')).toHaveCount(0);
    await link('Verser à AUBERGE DU LAC').click();
    await expect(page.getByLabel('Montant', {exact:true})).toHaveValue('1700');
    await page.locator('.back').click();
    await link('Verser le montant échu à AUBERGE DU LAC').click();
    await expect(page.getByLabel('Montant', {exact:true})).toHaveValue('200');
    await expect(page.locator('select[name=match]')).toHaveValue('none');
    // Existing undated payment, still accessible through the old bookmark.
    execFileSync('php', ['-r', `
      require 'bootstrap.php';
      (new PDO("sqlite:$storage/msa.sqlite"))->exec('UPDATE movements SET paid_on = NULL WHERE provider_id = 1');
    `], { cwd, env });
    await page.goto(url + '?p=1&page=payment&provider=1');
    await expect(page.locator('[name=date]')).toHaveValue('');
    await button('Ouvrir le calendrier').click();
    await expect(page.getByRole('dialog')).toContainText('LuMaMeJeVeSaDi');
    await checkLayout('calendrier');
    await button('Aujourd’hui').click();
    await page.locator('[name=match]').selectOption('2');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(page.locator('tfoot td')).toHaveText(["100", "1'700", "1'600", "100"]);
    await editSuppliers.click();
    await link('Factures de AUBERGE DU LAC').click();
    await expect(page.locator('.document .op-trigger').first()).toHaveAttribute('title',/Taxe · Échu · 100/);
    await expect(page.getByRole('img',{name:'Facture échue'})).toHaveCSS('color','rgb(224, 120, 11)');
    await expect(page.getByRole('img',{name:'Facture ouverte'})).toHaveCSS('color','rgb(0, 136, 180)');
    await expect(page.locator('.document .op-invoice').last()).toHaveAttribute('title',"Dû · 1'500");
    await checkLayout('factures');
    await page.locator('.doc-line').first().click();
    await page.getByLabel('Montant facturé').fill('250');
    await button('Enregistrer la facture').click();
    await actorsTab(page, 'Prestataires');
    await editSuppliers.click();
    await link('Versements à AUBERGE DU LAC').click();
    await page.locator('.doc-line').first().click();
    await expect(page.locator('[name=date]')).not.toHaveValue('');
    await page.getByLabel('Montant').fill('120');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await actorsTab(page, 'Prestataires');
    await expect(page.locator('tbody td')).toHaveText(["120", "1'750", "1'630", "130"]);
    await actorsTab(page, 'Participants');
    await showAllParties.click();
    await button('Modifier les participants').click();
    await expect(link('Participation de Lou')).toHaveAttribute('href','?p=1&page=claim&person=1&doc=1&edit=1&from=ops');
    await link('Participation de Lou').click();
    await expect(page.getByRole('dialog',{name:'Modifier la facture'})).toBeVisible();
    await page.getByLabel('Montant facturé').fill('500');
    await button('Enregistrer la facture').click();
    await expect(link('Participation de Lou')).toHaveText("500");
    await link('Encaissements de Lou').click();
    await expect(page.locator('.doc-line')).toHaveCount(2);
    await expect(page.getByRole('dialog', {name:'Encaissements de Lou'})).toBeVisible();
    await page.locator('.doc-line').first().click();
    await button('‹ Liste').click();
    await page.locator('.doc-line').first().click();
    await dialog.getByLabel('Montant',{exact:true}).fill('230');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(dialog).toBeHidden();
    await expect(link('Encaissements de Lou')).toHaveText("430");
    await actorsTab(page, 'Participants');
    await expect(page.locator('tbody tr').filter({hasText:'Lou'}).locator('td')).toHaveText(["430","500","70","0"]);
    await button('Modifier les participants').click();
    await expect(debtorNameLinks).toHaveCount(0);
    await link('Modifier Lou').click();
    await expect(page.getByText(/Retrait impossible/)).toBeVisible();
    await page.getByLabel('Nom', { exact: true }).fill('Louise');
    await page.getByLabel('Informations sur les documents').fill('Louise <D>\nLausanne');
    await page.getByLabel('Notes et commentaires').fill('Note interne Louise\nAutre ligne');
    await button('Enregistrer le participant').click();
    await expect(link('Modifier Louise')).toBeVisible();
    await link('+ Ajouter').click();
    await page.getByLabel('Nom', { exact: true }).fill('Zoé');
    await page.getByLabel('Adresse courriel').fill('zoe@example.invalid');
    await button('Enregistrer le participant').click();
    await button('Modifier les participants').click();
    await expect(link('+ Ajouter')).toHaveCount(0);
    await search.fill('zoe');
    await button('20').click();
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await button('Modifier les participants').click();
    await link('Modifier Zoé').click();
    await page.getByText('Retirer ce participant').click();
    await button('Confirmer le retrait').click();
    await expect(page.locator('tbody tr')).toHaveCount(2);
    await link('Retirés').click();
    await button('Réactiver').click();
    await expect(page.locator('tbody tr')).toHaveCount(3);
    await expect(button('20')).toHaveAttribute('aria-pressed', 'true');
    await link('Aperçu').click();
    await button('Tous').click();
    await expect(page.locator('#movements .row')).toHaveCount(6);
    await expect(page.locator('.cash h2')).toHaveText("550.-");
    await page.locator('#movements').scrollIntoViewIfNeeded();
    await checkLayout('mouvements');
    for (const width of [1280,320,360]) {
      await page.setViewportSize({width,height:840});
      await page.locator('#movements').scrollIntoViewIfNeeded();
      const aligned = await page.locator('.movement summary').evaluateAll(rows => rows.every(row => {
        const bounds = row.getBoundingClientRect();
        const title = row.querySelector('.movement-title').getBoundingClientRect();
        const extra = row.querySelector('.movement-extra')?.getBoundingClientRect();
        const date = row.querySelector('time')?.getBoundingClientRect();
        const amount = row.querySelector('strong').getBoundingClientRect();
        const phone = innerWidth <= 650;
        return Math.abs(title.left - bounds.left) < 1 && amount.right > bounds.right - 40
          && (!date || date.right < amount.left) && (date || amount).left > title.right
          && (!extra || (extra.right < (date || amount).left && (phone || (title.right < extra.left
            && Math.abs(extra.left - rows[0].querySelector('.movement-extra').getBoundingClientRect().left) < 1))))
          && (phone ? bounds.height >= 44 && bounds.height <= 46 : bounds.height <= 40);
      }));
      expect(aligned).toBe(true);
      await checkLayout('mouvements-' + width);
    }
    const movement = page.locator('#movements details').first();
    await movement.locator('summary').click();
    await expect(movement.locator('.movement-info')).toContainText('Pièce n°');
    await expect(movement.locator('.movement-info')).toBeVisible();
    await movement.locator('summary').click();
    await expect(movement.locator('.movement-info')).toBeHidden();
    await headerLink(page, 'Configuration du projet');
    await page.getByLabel('Nom du projet').fill('Essai association');
    await page.getByLabel('Débiteurs').selectOption('members');
    await page.getByLabel('Créanciers').selectOption('suppliers');
    await button('Enregistrer la configuration').click();
    await expect(page.getByLabel('Devise de base')).toBeDisabled();
    await page.locator('.back').click();
    await expect(page.getByRole('heading', {name:'Essai association'})).toBeVisible();
    await expect(page.locator('.cash h2')).toHaveText("550.-");
    await actorsTab(page, 'Membres');
    await expect(headers).toHaveText(['Membre', 'Encaissé', 'Cotisation', 'Dû', 'Échu']);
    await expect(page.locator('.budget-hint')).toHaveText('Sélectionner Dû ou Échu pour un encaissement, Cotisation pour une facture.');
    await expect(debtorNameLinks.filter({hasText:'Louise'})).toBeVisible();
    await expect(link('Cotisation de Louise')).toHaveText("500");
    const openProjects = async () => {
      if (await page.locator('.brand').isVisible()) await link('GSA · Mes activités').click();
      else await headerLink(page, 'Mes activités');
    };
    await openProjects();
    await expect(link('Essai association')).toHaveAccessibleDescription('4 membres · 1 fournisseur');
    await link('Essai association').click();
    await headerLink(page, 'Configuration du projet');
    await page.getByLabel('Débiteurs').selectOption('clients');
    await button('Enregistrer la configuration').click();
    await page.locator('.back').click();
    await actorsTab(page, 'Clients');
    await expect(headers).toHaveText(['Client', 'Encaissé', 'Créances', 'Dû', 'Échu']);
    await expect(page.locator('.budget-hint')).toHaveText('Sélectionner Dû ou Échu pour un encaissement, Créances pour une facture.');
    await expect(debtorNameLinks.filter({hasText:'Louise'})).toBeVisible();
    await expect(page).toHaveURL(/page=debitors/);
    await expect(link('Créance de Louise')).toHaveText("500");
    await page.setViewportSize({width: 1280, height: 800});
    await actorsTab(page, 'Fournisseurs');
    await expect(headers).toHaveText(['Fournisseur', 'Versé', 'Facturé', 'Dû', 'Échu']);
    await expect(page).toHaveURL(/page=creditors/);
    await page.goto(url + '?p=1&page=participants&edit=1');
    await expect(page).toHaveURL(/page=debitors/);
    await expect(link('+ Ajouter')).toBeVisible();
    await page.goto(url + '?p=1&page=providers');
    await expect(page).toHaveURL(/page=creditors/);
    await expect(link('+ Ajouter')).toHaveCount(0);
    await checkLayout('prestataires-desktop');
    await expectSiteTools(page,false);
    await openProjects();
    await expectSiteTools(page,true);
    await headerLink(page, 'Mises à jour');
    await expect(page).toHaveURL(url+'?page=updates');
    await expectSiteTools(page,false);
    await link('‹ Mes activités').click();
    await expect(link('Essai association')).toHaveAccessibleDescription('4 clients · 1 fournisseur');
    await page.setViewportSize({ width: 360, height: 760 });
    await link('+ Ajouter').click();
    await page.getByLabel('Nom du projet').fill('Voyage été');
    await expectSiteTools(page,false);
    await page.getByText('Catalogue (1512)').click();
    await page.getByLabel('Rechercher une icône').fill('montagnes');
    await button('Montagnes').click();
    await expect(page.getByLabel('Icône du projet')).toHaveValue('mountains');
    await checkLayout('nouveau-projet');
    await button('Créer le projet').click();
    await expect(page.getByRole('heading', {name: 'Voyage été'})).toBeVisible();
    await expect(page.locator('.cash h2')).toHaveText("0.-");
    await openBudget();
    await expect(link('+ Poste')).toHaveCount(0);
    await button('Modifier le budget').click();
    await link('+ Poste').click();
    await page.getByLabel('Nom du poste').fill('Transport');
    await page.getByLabel('Montant du budget').fill('200');
    await button('Ajouter le poste').click();
    await expect(page.locator('tbody td')).toHaveText(["0", "0", "200", "200"]);
    await openProjects();
    await expect(link('Voyage été')).toHaveAccessibleDescription('0 participant · 0 prestataire');
    await checkLayout('projets-effectifs');
    await link('+ Ajouter').click();
    await page.getByLabel('Nom du projet').fill('Voyage été');
    await button('Créer le projet').click();
    await expect(page.getByRole('alert')).toContainText('déjà');
    await openProjects();
    await button('Archiver Essai association').click();
    await expect(link('Essai association')).toHaveCount(0);
    await page.getByRole('link', {name:/^Archivées/}).click();
    await expect(link('Essai association')).toHaveAccessibleDescription('4 clients · 1 fournisseur');
    await link('Essai association').click();
    await expect(page.locator('.cash h2')).toHaveText("550.-");
    await expect(link('Encaisser')).toHaveCount(0);
    await expect(link('Configuration du projet')).toHaveCount(0);
    await openBudget();
    await expect(link('+ Poste')).toHaveCount(0);
    await expect(button('Modifier le budget')).toHaveCount(0);
    await expect(link('Ajouter une dépense pour Logement')).toHaveCount(0);
    await actorsTab(page, 'Clients');
    await expect(link('+ Ajouter')).toHaveCount(0);
    await expect(page.locator('tbody tr')).toHaveCount(3);
    await showAllParties.click();
    await expect(page.locator('tbody tr')).toHaveCount(4);
    const blockedEdit = await page.request.post(url + '?p=1&page=participant', {form: {
      csrf, action: 'participant', name:'Interdit', email:'forbidden@example.invalid'
    }});
    expect(blockedEdit.status()).toBe(403);
    await link('Archivé').click();
    await checkLayout('projets-archives');
    await button('Réactiver Essai association').click();
    await openProjects();
    await link('Essai association').click();
    await expect(page.locator('.cash h2')).toHaveText("550.-");
    await expect(link('Encaisser')).toBeVisible();
    execFileSync('php', ['-r', `
      require 'bootstrap.php'; require 'app/Accounts.php'; require 'app/Projects.php'; require 'app/Rates.php';
      $projects = (new Accounts($storage))->projects(1);
      for ($i = 1; $i <= 51; ++$i) $projects->createProject(sprintf("École %02d", $i));
    `], {cwd, env});
    await openProjects();
    await expect(page.locator('.project-list li')).toHaveCount(10);
    await checkLayout('projets-mobile');
    await search.fill('ecole');
    await search.press('Enter');
    await expect(link('École 01')).toBeVisible();
    await button('Suivants ›').click();
    await expect(link('École 11')).toBeVisible();
    await button('20').click();
    await expect(page.locator('.project-list li')).toHaveCount(20);
    await button('50').click();
    await expect(page.locator('.project-list li')).toHaveCount(50);
    await button('Tous').click();
    await expect(page.locator('.project-list li')).toHaveCount(51);
    await link('Effacer').click();
    await expect(page.locator('.project-list li')).toHaveCount(53);
    await page.setViewportSize({width: 1280, height: 800});
    await search.fill('voyage ete');
    await search.press('Enter');
    await expect(page.locator('.project-list li')).toHaveCount(1);
    await checkLayout('projets-recherche');
    await link('Voyage été').click();
    await openProjects();
    await expect(button('Tous')).toHaveAttribute('aria-pressed', 'true');
    await expect(button('Se déconnecter')).toBeInViewport();
    await button('Se déconnecter').click();
    await page.goto(url + '?p=1&page=participants');
    await expect(page.getByRole('heading')).toHaveText('Connexion');
    await expect(page.locator('body')).not.toContainText('lou@example.invalid');
    await page.getByLabel('Adresse courriel ou identifiant').fill(email);
    await page.getByLabel('Mot de passe').fill(password);
    await button('Se connecter').click();
    await openProfile();
    await button('Se déconnecter').click();
    await link('Connexion par code local').click();
    await expect(page.locator('input[type=password]')).toHaveCount(0);
    await page.getByLabel('Adresse courriel ou identifiant').fill('Alex');
    await button('Demander un code local').click();
    await expect(page.getByRole('status')).toContainText('mail-test');
    const ownerPin = readFileSync(join(directory, 'mail-test/1.txt'),'utf8').match(/code GSA est (\d{4})/)[1];
    await checkLayout('code-local');
    await page.getByLabel('Adresse courriel ou identifiant').fill(email);
    await page.getByLabel('Code à 4 chiffres').fill(ownerPin);
    await button('Valider le code').click();
    await page.goto(url + '?p=1');
    await openProfile();
    await expect(page).toHaveURL(url + '?page=profile&p=1');
    await expect(page.locator('.back, .profile-link')).toHaveCount(0);
    await expect(link('Essai association')).toHaveAttribute('href','?p=1');
    await expect(link('Essai association').locator('.project-glyph')).toBeVisible();
    await expect(page.getByLabel('Nouveau mot de passe')).toHaveAttribute('minlength', '8');
    await expect(page.getByText('8 caractères, dont une majuscule et un caractère spécial.')).toBeVisible();
    await expect(page.getByText('Apparaît dans vos partages de frais.',{exact:true})).toBeVisible();
    await expect(page.getByLabel('Pseudonyme')).toHaveValue('alex');
    await expect(page.getByText("Nom d'utilisateur utilisé lors de la connexion.",{exact:true})).toBeVisible();
    await expect(page.getByLabel('Mode de connexion')).toHaveValue('both');
    await checkLayout('profil');
    await page.getByLabel('Mode de connexion').selectOption('password');
    await button('Enregistrer mon profil').click();
    await expect(page.getByRole('alert')).toContainText('Définissez un mot de passe');
    await page.getByLabel('Mode de connexion').selectOption('both');
    const changedPassword = 'Accès!42';
    await page.getByLabel('Nouveau mot de passe').fill(changedPassword);
    await page.getByLabel('Confirmer le mot de passe').fill(changedPassword);
    await button('Enregistrer mon profil').click();
    await expect(page.getByRole('status')).toHaveText('Profil enregistré.');
    await button('Se déconnecter').click();
    await page.getByLabel('Adresse courriel ou identifiant').fill('alex');
    await page.getByLabel('Mot de passe').fill(changedPassword);
    await button('Se connecter').click();
    await expect(link('Mon profil')).toBeVisible();
    await page.goto(url + '?p=1&page=budget&edit=1');
    await expect(page).toHaveURL(/page=documents/);
    await expect(page).toHaveURL(/report=budget/);
    await expect(button('Modifier le budget')).toHaveAttribute('aria-pressed','true');
    await expect(link('+ Poste')).toBeVisible();
    await button('Modifier le budget').click();
    await expect(link('+ Poste')).toHaveCount(0);
    await page.setViewportSize({width: 360, height: 760});
    async function geometry() {
      await expect(page.locator('.balance')).toHaveCSS('border-spacing', /^0px( 0px)?$/);
      return page.locator('.balance tr > *').evaluateAll(cells => cells.map(cell => {
        const { x, y, width, height } = cell.getBoundingClientRect();
        return [x, y + window.scrollY, width, height];
      }));
    }
    for (const width of [360,1280]) {
      await page.setViewportSize({width, height: 880});
      for (const [tab, toggle] of [['Clients','Modifier les clients'],['Fournisseurs','Modifier les fournisseurs'],['Budget','Modifier le budget']]) {
        if (tab === 'Budget') await openBudget();
        else await actorsTab(page, tab);
        const before = await geometry();
        await button(toggle).click();
        expect(await geometry(), tab + ' ' + width).toEqual(before);
        if (width === 360) await checkLayout('edition-' + tab);
      }
    }
    await page.setViewportSize({width: 360, height: 760});
    await link('Modifier Logement').click();
    await expect(page.getByLabel('Type de poste')).toHaveValue('6');
    await expect(page.getByLabel('Type de poste').locator('option[value="1"]')).toBeDisabled();
    await expect(page.getByLabel('Poste négatif')).toBeDisabled();
    await page.getByLabel('Nom du poste').fill('Chalet');
    await page.getByLabel('Montant du budget').fill('1800');
    await button('Enregistrer le poste').click();
    await expect(page.locator('tbody tr').filter({hasText:'Chalet'}).locator('td')).toHaveText(["320","1'200","1'800","400"]);
    await actorsTab(page, 'Clients');
    await link('Créance de Louise').click();
    await expect(page.getByRole('heading',{name:'Ajouter une facture'})).toBeVisible();
    await expect(page.getByLabel('Type de document')).toHaveCount(0);
    await page.getByLabel('Libellé').fill('Supplément');
    await page.getByLabel('Montant facturé').fill('25');
    await page.getByLabel('Échéance').fill('2025-01-01');
    await button('Enregistrer la facture').click();
    const louise = page.locator('.debitors tbody tr').filter({hasText:'Louise'});
    await expect(louise.locator('td')).toHaveText(["430","525","95","25"]);
    await expect(page.locator('.debitors tfoot td.over')).toHaveText("25");
    await expect(page.locator('th[aria-sort="descending"]')).toHaveText('Échu');
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Louise');
    await link('Encaisser pour Louise').click();
    await expect(page.getByLabel('Montant', {exact:true})).toHaveValue('95');
    await page.locator('.back').click();
    await link('Encaisser le montant échu pour Louise').click();
    await expect(page.getByLabel('Montant', {exact:true})).toHaveValue('25');
    await expect(page.locator('[name=target]')).toHaveValue('1');
    await page.locator('.back').click();
    await link('Aperçu').click();
    await link('Encaisser').click();
    const selectedBill = await page.locator('select[name=match] option').filter({hasText:'Supplément'}).getAttribute('value');
    await page.locator('[name=match]').selectOption(selectedBill);
    await expect(page.getByLabel('Montant')).toHaveValue('25');
    await button('Enregistrer l’encaissement').click();
    await expect(page.locator('.cash h2')).toHaveText("575.-");
    await actorsTab(page, 'Clients');
    await expect(louise.locator('td')).toHaveText(["455","525","70","0"]);
    await expect(link('Encaisser le montant échu pour Louise')).toHaveCount(0);
    await link('Aperçu').click();
    await link('Partage').click();
    await expect(page.locator('.group tbody tr')).toHaveCount(1);
    await expect(page.locator('.group')).not.toContainText('Louise');
    await expect(page.locator('.group .back')).toHaveCount(0);
    await link('Aperçu').click();
    await link('Dépense').click();
    await page.locator('select[name=match]').selectOption('1');
    await expect(page.locator('select[name=provider]')).toHaveValue('1');
    await expect(page.locator('select[name=target]')).toHaveValue('2');
    await page.getByLabel('Montant').fill('50');
    await page.getByLabel('Payé par').selectOption('1');
    await expect(page.locator('[name="shares[]"]')).toHaveCount(0);
    await button('Enregistrer la dépense').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la dépense').click();
    await expect(page.locator('.cash h2')).toHaveText("575.-");
    await page.locator('.share-link').click();
    await expect(page.locator('.row').first()).toContainText('Projet → Alex');
    await checkLayout('avances');
    await page.getByText('Rembourser ›').click();
    await expect(page.getByLabel('Montant')).toHaveValue('50');
    await page.locator('.back').click();
    await page.locator('.back').click();
    await link('Documents').click();
    await expect(page.locator('.journal, .listing, .new-doc, .pencil')).toHaveCount(0);
    const reports = page.locator('.report-list a');
    const titles = ['Budget','Bilan','Compte de résultat','Balances de vérifications','Journal','Extrait de compte','État des créances','État des dettes'];
    await expect(reports).toHaveText(['Devis','Factures',...titles]);
    await checkLayout('catalogue-documents');
    for (const [index, title] of titles.entries()) {
      await reports.nth(index + 2).click();
      await expect(page.locator('#report-title')).toHaveText(title,{useInnerText:true});
      if (!['Budget','Journal'].includes(title)) await expect(page.locator('.report form[method=post], .report .pencil')).toHaveCount(0);
      await checkLayout('rapport-' + index);
      await expect(page.locator('body')).not.toContainText('Note interne');
      if (index === 0) {
        await expect(button('Modifier le budget')).toBeVisible();
        await page.emulateMedia({media:'print'});
        await expect(page.locator('.report .edit-mode')).toBeHidden();
        await expect(page.locator('.report .budget-actions')).toBeHidden();
        await expect(page.locator('.report .budget')).toBeVisible();
        await page.emulateMedia({media:'screen'});
        await expect(page.locator('.report tbody tr').filter({hasText:'Chalet'}).locator('td')).toHaveText(["370","1'200","1'800","400"]);
      } else if (index === 1) {
        await expect(page.locator('.report-section')).toContainText(['Résultat de l’exercice']);
        const totals = await page.locator('.report-total dd').allTextContents();
        expect(totals).toHaveLength(2);
        expect(totals[0]).toEqual(totals[1]);
        await page.emulateMedia({media:'print'});
        await expect(page.locator('nav')).toBeHidden();
        await expect(page.locator('.report-tools')).toBeHidden();
        await expect(page.locator('.report')).toBeVisible();
        await page.emulateMedia({media:'screen'});
      } else if (title === 'Balances de vérifications') {
        await expect(headers).toHaveText(['Compte', 'Solde initial', 'Débit', 'Crédit', 'Solde final']);
        await expect(page.locator('.trial tr').filter({hasText:'Liquidités disponibles'}).locator('td').last()).toHaveText("125.02");
        await expect(page.locator('.undated')).toContainText('sans date');
        const totals = await page.locator('.trial tfoot td').allTextContents();
        expect(totals[1]).toEqual(totals[2]);
        expect(totals[0]).toEqual('0');
        expect(totals[3]).toEqual('0');
      } else if (title === 'Journal') {
        await expect(page.locator('.entries')).toContainText('Encaissement');
        await expect(page.locator('.entries')).toContainText('Rue du Lac 1');
        await expect(page.locator('.entries')).not.toContainText('Devis reçu');
      } else if (title === 'Extrait de compte') {
        await expect(page.locator('tfoot td')).toHaveText("575.02");
        await page.getByLabel('Compte', {exact:true}).selectOption('d1');
        await button('Afficher').click();
        await expect(page.locator('tfoot td')).toHaveText("70");
        await expect(page.locator('.contact-info')).toHaveText('Louise <D> Lausanne');
        await expect(page.locator('body')).not.toContainText('Note interne');
        await page.getByLabel('Compte', {exact:true}).selectOption('c1');
        await button('Afficher').click();
        await expect(page.locator('.contact-info')).toHaveText('Rue du Lac 1 Genève');
        await expect(page.locator('body')).not.toContainText('Note interne');
      } else if (title === 'État des créances') {
        await expect(page.locator('.report')).toContainText('Lausanne');
      } else if (title === 'État des dettes') {
        await expect(page.locator('.report')).toContainText('Genève');
      }
      await page.locator('.report-tools a').click();
    }
    await page.setViewportSize({width:1280,height:900});
    await checkLayout('catalogue-documents-desktop');
    await page.setViewportSize({width:360,height:760});
    await link('Aperçu').click();
    await expect(link('Opérations ›')).toHaveCount(0);
    await link('Journal ›').click();
    await expect(page).toHaveURL(/report=journal/);
    await expect(button('Modifier le journal')).toBeVisible();
    await page.goto(url + '?p=1&page=journal&kind=invoice&party=d1&q=Suppl%C3%A9ment');
    await expect(page).toHaveURL(url + '?p=1&page=ops&kind=invoice&party=d1&q=Suppl%C3%A9ment');
    await expect(page.locator('.document')).toHaveCount(1);
    await expect(page.getByLabel('Rechercher une opération')).toHaveValue('Supplément');
    await link('Opérations').click();
    await expect(page).toHaveURL(url + '?p=1&page=ops');
    await expect(page.locator('nav [aria-current]')).toHaveText('Opérations');
    await expect(page.locator('[href*="page=journal"], [href*="from=journal"]')).toHaveCount(0);
    await page.getByLabel('Type de document').selectOption('invoice');
    await page.getByLabel('Personne ou entreprise').selectOption('d1');
    await button('Rechercher').click();
    await expect(page.locator('.document')).toHaveCount(2);
    const paidLine = page.locator('.document').filter({hasText:'Supplément'});
    await expect(paidLine.getByRole('img',{name:'Facture réglée'})).toHaveCSS('color','rgb(0, 133, 114)');
    await expect(paidLine).not.toContainText('Réglée');
    await link('Tout effacer').click();
    await button('Tous').click();
    await checkLayout('journal');
    await page.setViewportSize({width:1280,height:900});
    await checkLayout('journal-desktop');
    await openBudget();
    await page.setViewportSize({width:360,height:760});
    const addItem = async (name, kind, amount) => {
      await button('Modifier le budget').click();
      await link('+ Poste').click();
      await expect(page.locator('.back')).toHaveAttribute('href', /page=documents&report=budget/);
      await page.getByLabel('Nom du poste').fill(name);
      const type = page.getByRole('combobox', {name:'Type de poste'});
      await expect(type.locator('option')).toHaveText(['1. Actifs','2. Passifs','3. Revenu','4. Charge de vente','5. Salaire',
        '6. Charge d’exploitation','7. Charges annexes','8. Impôts et charges extraordinaires','9. Clôture et hors comptabilité']);
      await type.selectOption(({asset:'1',liability:'2',income:'3',income_negative:'3',offbook:'9',salary:'5'})[kind]);
      if (kind.endsWith('_negative')) await page.getByLabel('Poste négatif').check();
      if (kind === 'offbook') await expect(page.getByLabel('Poste négatif')).toBeHidden();
      await page.getByLabel('Montant du budget').fill(amount);
      if (kind === 'asset') {
        await expect(page.getByRole('combobox', {name:'Solde suivi'})).toHaveValue('cash');
        await checkLayout('poste-caisse');
      }
      await button('Ajouter le poste').click();
      await expect(page).toHaveURL(/page=documents&report=budget/);
    };
    const budgetRow = name => page.locator('table.budget tbody tr').filter({hasText:name}).locator('td');
    await addItem('Caisse', 'asset', '1000');
    await expect(budgetRow('Caisse')).toHaveText(["575","1'000","425"]);
    await link('Consulter Caisse').click();
    await expect(page.locator('tfoot td')).toHaveText("575.02");
    await openBudget();
    await addItem('Ventes', 'income', '2000');
    await page.getByRole('link',{name:/encaissés sans poste de revenu/}).click();
    await expect(page.getByLabel('Type de document')).toHaveValue('no-income-item');
    await expect(page.locator('.doc-kind').first()).toContainText('Encaissement');
    await openBudget();
    await addItem('Rabais', 'income_negative', '100');
    await addItem('Emprunt', 'liability', '750');
    await addItem('Personnel', 'salary', '300');
    await addItem('Mémo', 'offbook', '900');
    await expect(budgetRow('Mémo')).toHaveText(["900"]);
    await expect(page.locator('#budget-9')).toHaveText('9. Clôture et hors comptabilité');
    await expect(page.locator('.report-total dd')).toHaveText("−1'500");
    await actorsTab(page, 'Clients');
    await button('Modifier les clients').click();
    await link('Encaissements de Louise').click();
    await page.locator('.doc-line').first().click();
    await expect(page.getByLabel('Poste de revenu')).toHaveValue('');
    const receiptAmount = Number(await page.getByLabel('Montant', {exact:true}).inputValue());
    await page.getByLabel('Poste de revenu').selectOption({label:'Ventes'});
    await button('Enregistrer la modification').click();
    await expect(dialog).toBeHidden();
    await openBudget();
    await expect(budgetRow('Ventes').first()).toHaveText(String(receiptAmount));
    await expect(budgetRow('Caisse').first()).toHaveText("575");
    await link('Ajouter un mouvement pour Emprunt').click();
    await page.getByLabel('Montant', {exact:true}).fill('50');
    await button('Enregistrer le mouvement').click();
    await expect(budgetRow('Caisse').first()).toHaveText("625");
    await expect(budgetRow('Emprunt')).toHaveText(["50","750","700"]);
    await link('Ajouter un mouvement pour Rabais').click();
    await page.getByLabel('Montant', {exact:true}).fill('50');
    await button('Enregistrer le mouvement').click();
    await expect(budgetRow('Rabais')).toHaveText(["−50",'—',"−100","−50"]);
    const budgetDimensions = async () => {
      // La réponse HTML peut arriver avant la feuille de style du budget.
      await expect(page.locator('.budget').first()).toHaveCSS('table-layout','fixed');
      return page.locator('.budget tr > *').evaluateAll(cells => cells.map(c => [c.offsetWidth, c.offsetHeight]));
    };
    const beforeEdit = await budgetDimensions();
    await button('Modifier le budget').click();
    const duringEdit = await budgetDimensions();
    expect(duringEdit).toEqual(beforeEdit);
    await button('Modifier le budget').click();
    await expect(budgetRow('Caisse').first()).toHaveText("575");
    await page.evaluate(() => window.scrollTo(0,0));
    await checkLayout('budget-groupes');
    await page.setViewportSize({width:1280,height:1250});
    await checkLayout('budget-groupes-desktop');
    await button('Modifier le budget').click();
    await link('Collecté pour Ventes').click();
    await expect(page.locator('.document')).toHaveCount(1);
    await page.locator('.doc-line').click();
    await expect(page.getByLabel('Poste de revenu').locator('option:checked')).toHaveText('Ventes');
    await page.locator('.back').click();
    await page.setViewportSize({width:1280,height:900});
    await headerLink(page, 'Configuration du projet');
    await button('Types de postes du budget').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await checkLayout('types-ordinateur');
    await expect(page.locator('.type-setting')).toHaveCount(9);
    for (const number of [4,5,6,7,8]) {
      await expect(page.getByLabel('Fonctionnement du type ' + number)).toHaveValue('expense');
    }
    await page.getByLabel('Nom du type 5').fill('Rémunérations');
    await page.getByLabel('Fonctionnement du type 7').selectOption('income');
    await page.getByLabel('Autoriser les postes négatifs du type 7').uncheck();
    await page.setViewportSize({width:360,height:760});
    await page.locator('.type-setting').nth(3).scrollIntoViewIfNeeded();
    await checkLayout('types-mobile');
    await button('Enregistrer les types').click();
    await expect(page.getByRole('status')).toHaveText('Types de postes enregistrés.');
    await page.locator('.back').click();
    await openBudget();
    await expect(page.locator('#budget-5')).toHaveText('5. Rémunérations');
    await button('Modifier le budget').click();
    await link('+ Poste').click();
    await page.getByLabel('Type de poste').selectOption('7');
    await expect(page.getByLabel('Poste négatif')).toBeHidden();
    await page.locator('.back').click();
    await button('Modifier le budget').click();
    await link('Modifier Chalet').click();
    await page.getByLabel('Type de poste').selectOption('5');
    await button('Enregistrer le poste').click();
    await expect(page.locator('table[aria-labelledby=budget-5] tbody')).toContainText('Chalet');
    await expect(budgetRow('Chalet')).toHaveText(["370","1'200","1'800","400"]);
    await expect(budgetRow('Caisse').first()).toHaveText("575");
    await page.setViewportSize({width:1280,height:900});
    await headerLink(page, 'Configuration du projet');
    const access = page.locator('.access li');
    await expect(access).toHaveCount(1);
    await expect(access).toContainText(['Alex · test@example.invalid Propriétaire · Vous']);
    await expect(access.getByRole('button')).toHaveCount(0);
    const invite = page.getByRole('dialog', { name: 'Inviter une personne' });
    await checkLayout('settings-desktop');
    await button('+ Inviter').click();
    await expect(invite).toBeVisible();
    await expect(invite.locator('input[type=email]')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(button('+ Inviter')).toBeFocused();
    await page.setViewportSize({width:360,height:760});
    await button('+ Inviter').click();
    await button('Annuler').click();
    await expect(invite).toBeHidden();
    await button('+ Inviter').click();
    await checkLayout('inviter');
    await page.getByLabel('Adresse courriel', {exact:true}).fill(email);
    await invite.getByLabel('Rôle').selectOption('admin');
    await button('Envoyer l’invitation').click();
    await expect(invite.getByRole('alert')).toContainText('ne peut pas être invité');
    await expect(invite.getByLabel('Rôle')).toHaveValue('admin');
    await invite.getByLabel('Rôle').selectOption('entry');
    await page.getByLabel('Adresse courriel', {exact:true}).fill('guest@example.invalid');
    await button('Envoyer l’invitation').click();
    await expect(page.getByRole('status')).toContainText('test');
    await expect(invite).toBeHidden();
    await expect(access).toHaveCount(2);
    await expect(access.last()).toContainText('guest@example.invalid');
    await expect(access.last()).toContainText('Saisie');
    await checkLayout('settings-mobile');
    const pin = readFileSync(join(directory, 'mail-test/2.txt'),'utf8').match(/code GSA est (\d{4})/)[1];
    await openProfile();
    await button('Se déconnecter').click();
    await link('Connexion par code local').click();
    await page.getByLabel('Adresse courriel ou identifiant').fill('guest@example.invalid');
    await page.getByLabel('Code à 4 chiffres').fill(pin);
    await button('Valider le code').click();
    await expect(link('Mises à jour')).toHaveCount(0);
    await expect(link('Configuration du projet')).toHaveCount(0);
    await expect(page.locator('.cash h2')).toHaveText("575.-");
    await expect(link('Encaisser')).toBeVisible();
    await openBudget();
    await expect(link('+ Poste')).toHaveCount(0);
    await expect(button('Modifier le budget')).toHaveCount(0);
    expect((await page.request.get(url + '?p=1&page=settings')).status()).toBe(403);
    expect((await page.request.get(url + '?p=2')).status()).toBe(404);
    await openProfile();
    await expect(page.getByLabel('Mode de connexion')).toHaveValue('code');
    await expect(page.getByLabel('Nouveau mot de passe')).toBeHidden();
    await page.getByLabel('Pseudonyme').fill('autre');
    await page.getByLabel('Mode de connexion').selectOption('password');
    await page.getByLabel('Nouveau mot de passe').fill('Essai!42');
    await page.getByLabel('Confirmer le mot de passe').fill('Essai!42');
    await button('Enregistrer mon profil').click();
    await expect(page.getByRole('status')).toHaveText('Profil enregistré.');
    await button('Se déconnecter').click();
    await page.getByLabel('Adresse courriel ou identifiant').fill('AUTRE');
    await page.getByLabel('Mot de passe').fill('Essai!42');
    await button('Se connecter').click();
    await expect(page.locator('.cash h2')).toHaveText("575.-");
    expect(errors).toEqual([]);
    expect(readFileSync(join(directory, 'server-' + port + '.log'), 'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    try {
      expect(run('stop')).toContain('arrêté');
    } finally {
      rmSync(directory, { force: true, recursive: true });
    }
  }
});

test('plan comptable, regroupements, journal et extourne manuelle', async ({ page }) => {
  test.setTimeout(100000);
  page.setDefaultTimeout(8000);
  const directory = mkdtempSync(join(tmpdir(), 'msa-plan-web-'));
  const port = '18093';
  const url = 'http://127.0.0.1:' + port + '/';
  const env = { ...process.env, MSA_PORT: port, MSA_STORAGE_DIR: directory, MSA_MAIL_TEST: '1' };
  const run = command => execFileSync(join(__dirname, '..', 'server', command + '.sh'), { env, encoding: 'utf8' });
  const link = name => page.getByRole('link', {name, exact:true});
  const button = name => page.getByRole('button', {name, exact:true});
  const report = name => page.goto(url + '?p=1&page=documents&report=' + name);
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => { if (message.type() === 'error') errors.push(message.location().url + ' ' + message.text()); });
  async function check(name) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.screenshot({path:test.info().outputPath(name + '.png'),fullPage:true});
  }
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:360,height:760});
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('owner@example.invalid');
    await page.getByLabel('Mot de passe').fill('Simulation!0001');
    await button('Créer mon compte administrateur').click();
    await link('+ Ajouter').click();
    await page.getByLabel('Nom du projet').fill('Simulation');
    await page.getByLabel('Icône du projet').selectOption('mountains');
    await button('Créer le projet').click();
    await expect(link('Aperçu')).toBeVisible();
    expect(await page.evaluate(async () => (await document.fonts.load('24px Phosphor')).length)).toBe(1);
    await report('budget');
    await expect(button('Types de postes du budget')).toHaveCount(0);
    await expect(link('Plan comptable ›')).toHaveCount(0);
    await headerLink(page, 'Configuration du projet');
    await button('Types de postes du budget').click();
    await button('Texte').click();
    const types = page.getByLabel('Types en texte');
    await types.fill((await types.inputValue()).replace('5 - Salaire','51 - Personnel'));
    await button('Enregistrer les types').click();
    await expect(page.getByRole('status')).toHaveText('Types de postes enregistrés.');
    await link('Plan comptable ›').click();
    await expect(page).toHaveURL(/page=settings&report=plan/);
    await link('Modifier en texte').click();
    const chart = '1000 - Caisse\n1010 - Banque\n3000 - Séjours\n5110 - Salaires\n6010 - Bus';
    await page.locator('#accounts-source').fill(chart);
    await page.locator('#groups-source').fill('Trésorerie : 1000;1010-1050\nTrajets : 6010');
    await check('edition-plan');
    await button('Enregistrer le plan').click();
    await expect(page.getByRole('status')).toHaveText('Plan comptable enregistré.');
    await expect(page.locator('.chart-table')).toContainText('51. Personnel');
    await check('plan');
    await link('Salaires').click();
    await expect(button('Confirmer la suppression')).toBeHidden();
    await page.getByText('Supprimer le compte', {exact:true}).click();
    await expect(page.locator('.withdraw')).toContainText('5110 · Salaires');
    await check('suppression-compte');
    await button('Confirmer la suppression').click();
    await expect(page).toHaveURL(/page=settings&report=plan/);
    await expect(page.getByRole('status')).toHaveText('Compte supprimé.');
    await expect(page.locator('.chart-table')).not.toContainText('Salaires');
    await expect(page.locator('.chart-table')).not.toContainText('5110');
    const account = name => page.locator('.chart-table tbody tr').filter({hasText:name});
    await expect(account('Frais pris en charge par le groupe').locator('td').last()).toHaveText('6. Charge d’exploitation');
    for (const [name, code, family] of [['Participations','3000','3. Revenu'],
      ['Versements non affectés','1200','1. Actifs'], ['Encaissements non affectés','2300','2. Passifs']]) {
      const row = account(name);
      await row.getByText('Attribuer',{exact:true}).click();
      if (name === 'Participations') {
        await check('attribution-compte');
        await row.getByRole('link',{name:'3000 · Séjours'}).click();
        await expect(page.getByLabel('Nom du poste')).toHaveValue('Séjours');
      } else {
        await row.getByRole('link',{name:'+ Nouveau compte'}).click();
        await expect(page.getByLabel('Nom du poste')).toHaveValue(name);
        await page.getByLabel('Numéro de compte').fill(code);
      }
      await expect(page.getByRole('combobox',{name:'Solde suivi'}).locator('option:checked')).toHaveText(name);
      await button('Enregistrer le compte').click();
      await expect(row).toHaveCount(1);
      await expect(row.locator('th')).toHaveText(code);
      await expect(row.locator('td').last()).toHaveText(family);
      await expect(row.getByText('Attribuer',{exact:true})).toHaveCount(0);
    }
    await check('plan-comptes-automatiques');
    await link('Caisse').click();
    await expect(page.locator('.withdraw')).toContainText('solde automatique');
    await expect(page.locator('[name=action][value=delete-account]')).toHaveCount(0);
    await page.locator('.back').click();
    await link('Bus').click();
    await expect(page.getByLabel('Montant du budget')).toHaveValue('');
    await page.getByLabel('Montant du budget').fill('300');
    await button('Enregistrer le compte').click();
    await link('Bus').click();
    await expect(page.locator('.withdraw')).toContainText('Budget initial');
    await expect(page.locator('[name=action][value=delete-account]')).toHaveCount(0);
    await report('budget');
    await expect(page.getByText('Trésorerie',{exact:true})).toBeVisible();
    await link('Ajouter une dépense pour 6010 · Bus').click();
    await page.getByLabel('Montant',{exact:true}).fill('80');
    await page.getByLabel('Libellé').fill('Trajet');
    await button('Enregistrer la dépense').click();
    await expect(page).toHaveURL(/page=documents&report=budget/);
    await link('Aperçu').click();
    await link('Journal ›').click();
    await expect(page.locator('.entries td')).toHaveText(['6010 · Bus','1000 · Caisse',"80"]);
    await button('Modifier le journal').click();
    await link('Corriger Dépense 100000').click();
    await expect(page.locator('#correction select')).toHaveCount(0);
    const firstDay = '01.01.' + (await page.getByLabel('Date',{exact:true}).inputValue()).slice(-4);
    await page.getByLabel('Date',{exact:true}).fill(firstDay);
    await page.getByLabel('Montant').fill('60');
    await page.getByLabel('Libellé').fill('Navette');
    await check('correction');
    await button('Enregistrer la correction').click();
    await expect(page.locator('.entries')).toContainText(firstDay);
    await expect(page.locator('.entries')).toContainText('N° 100000');
    await expect(page.locator('.entries tr td').last()).toHaveText("60");
    await button('Modifier le journal').click();
    await link('+ Écriture').click();
    await page.getByRole('combobox',{name:'Débit',exact:true}).selectOption('cash');
    await page.getByRole('combobox',{name:'Crédit',exact:true}).selectOption({label:'6010 · Bus'});
    await page.getByLabel('Montant').fill('60');
    await page.getByLabel('Libellé').fill('Extourne');
    await button('Enregistrer l’écriture').click();
    await expect(page.locator('.entries')).toContainText('N° 100001');
    await expect(page.locator('.entries td')).toHaveText(['6010 · Bus','1000 · Caisse',"60",'1000 · Caisse','6010 · Bus',"60"]);
    await check('journal-mobile');
    await link('Opérations').click();
    await page.getByLabel('Type de document').selectOption('manual');
    await page.getByLabel('Rechercher une opération').fill('100001 Caisse');
    await button('Rechercher').click();
    await expect(page.locator('.document')).toHaveCount(1);
    await page.locator('.doc-line').click();
    await expect(page.locator('.movement-info')).toContainText('Crédit · 6010 · Bus');
    await link('Modifier').click();
    await expect(page.locator('#correction')).toContainText('N° 100001');
    await button('Enregistrer la correction').click();
    await expect(page).toHaveURL(/page=ops&resume=1/);
    await expect(page.getByLabel('Rechercher une opération')).toHaveValue('100001 Caisse');
    await link('Aperçu').click();
    await expect(page.locator('.cash h2')).toHaveText("0.-");
    await report('trial');
    await expect(page.locator('.trial tfoot td')).toHaveText(["0","120","120","0"]);
    await report('result');
    await button('Modifier le résultat').click();
    await page.locator('#layout-source').fill('Transports : 6000-6100');
    await button('Enregistrer la composition').click();
    await expect(page.locator('.subtotal summary')).toContainText('Transports');
    await check('composition');
    await report('budget');
    await expect(page.locator('.balance tbody tr').filter({hasText:'Bus'}).locator('td')).toHaveText(["0","0","300","300"]);
    await check('budget-plan');
    const compose = async text => {
      await button('Composer').click();
      await page.locator('#layout-source').fill(text);
      await button('Enregistrer la composition').click();
    };
    await compose('Élèves (net): 3000 - 3099\nAutres produits : 3100-3999');
    await expect(page.locator('.report h3')).toHaveText(['Élèves (net)']);
    await expect(page.locator('.budget tbody th')).toHaveText(['3000 · Séjours']);
    await expect(page.locator('.budget thead th')).toHaveText(['Poste','Collecté','Devis','Budget','Écart']);
    await expect(page.locator('.report')).not.toContainText('Autres comptes');
    await expect(page.locator('.report')).not.toContainText('Bus');
    await check('composition-budget');
    await compose('Aucun : 3900-3999');
    await expect(page.locator('.report')).toContainText('Aucun poste ne correspond');
    await expect(page.locator('.budget')).toHaveCount(0);
    await compose('');
    await expect(page.locator('.budget tbody th')).toContainText(['3000 · Séjours','6010 · Bus']);
    await headerLink(page, 'Configuration du projet');
    await link('Plan comptable ›').click();
    await link('Bus').click();
    await expect(page.locator('.withdraw')).toContainText('Suppression impossible');
    await expect(page.locator('[name=action][value=delete-account]')).toHaveCount(0);
    await page.goto(url + '?p=1&page=settings&report=plan&edit=1');
    const chartText = page.locator('#accounts-source');
    const upload = page.locator('[data-editor=accounts-source] input[type=file]');
    const planFile = '1000 - Liquidité : 500\n2800 - Capital : 500';
    await upload.setInputFiles({name:'plan.txt', mimeType:'text/plain', buffer:Buffer.from(planFile)});
    await expect(chartText).toHaveValue(planFile);
    await chartText.fill(planFile + '\n6010 - Bus : 20');
    await button('Enregistrer le plan').click();
    await expect(page.getByRole('alert')).toContainText('ligne 3');
    await chartText.fill(planFile.replace('Capital : 500','Capital : 499.99'));
    await button('Enregistrer le plan').click();
    await expect(page.getByRole('alert')).toContainText('0.01 CHF au crédit');
    await chartText.fill(planFile);
    await button('Enregistrer le plan').click();
    await expect(account('Liquidité').locator('.initial-amount')).toHaveText('500 D');
    await expect(account('Capital').locator('.initial-amount')).toHaveText('500 C');
    const piece = page.locator('.opening-summary a');
    const reference = await piece.textContent();
    await page.setViewportSize({width:320,height:760});
    await check('plan-initial-320');
    await page.setViewportSize({width:1280,height:850});
    await check('plan-initial-desktop');
    await piece.click();
    await expect(page.locator('#opening')).toContainText('Soldes initiaux');
    await expect(page.locator('#opening')).toContainText('2800 · Capital');
    await page.goto(url + '?p=1&page=settings&report=plan&edit=1');
    const originalPlan = await chartText.inputValue();
    expect(originalPlan).toContain(planFile.split('\n')[0]);
    await chartText.fill(originalPlan.replaceAll(': 500', ': 600'));
    await button('Enregistrer le plan').click();
    await expect(piece).toHaveText(reference);
    await expect(account('Capital').locator('.initial-amount')).toHaveText('600 C');
    await page.goto(url + '?p=1&page=ops');
    await expect(page.locator('.doc-line').filter({hasText:'Soldes initiaux'})).toHaveCount(1);
    expect(errors).toEqual([]);
    expect(readFileSync(join(directory,'server-' + port + '.log'),'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('encaissements sur une liste filtrée, pagination et défilement', async ({page}) => {
  test.setTimeout(70000);
  const directory = mkdtempSync(join(tmpdir(), 'msa-encaissements-'));
  const port = '18095';
  const url = 'http://127.0.0.1:' + port + '/';
  const cwd = join(__dirname, '..');
  const env = {...process.env, MSA_PORT:port, MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const button = name => page.getByRole('button',{name,exact:true});
  const email = 'admin@example.invalid';
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:360,height:600});
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill(email);
    await page.getByLabel('Mot de passe').fill('Test!Compta1');
    await button('Créer mon compte administrateur').click();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    const participants = Array.from({length:42}, (_,i) => ({
      name: 'Équipe ' + String(i + 1).padStart(2,'0'), email:'m'+i+'@example.invalid', received:100,
    }));
    participants.push({name:'Autre', email:'autre@example.invalid', received:50});
    const data = {name:'Gestion',admin:{name:'Admin',username:'admin',email},fee:150,participants,budget:{Frais:500}};
    execFileSync('php',['bin/import-project.php'],{env,cwd,input:JSON.stringify(data)});
    await page.goto(url + '?p=1&page=debitors&edit=1');
    await page.getByRole('searchbox').fill('equipe');
    await button('20').click();
    await button('Suivants ›').click();
    await expect(page.locator('.pages small')).toHaveText('Page 2');
    const source = page.getByRole('link',{name:'Encaissements de Équipe 37'});
    await source.scrollIntoViewIfNeeded();
    const y = await page.evaluate(() => scrollY);
    expect(y).toBeGreaterThan(0);
    const requests = [];
    page.on('request', request => requests.push(request.url()));
    await source.click();
    await button('Rechercher et trier').click();
    const invoiceSearch = page.getByRole('searchbox', {name:'Rechercher une facture'});
    await invoiceSearch.fill('équipe 37');
    await expect(page.locator('.bill-row')).toHaveCount(1);
    await invoiceSearch.clear();
    await expect(page.locator('.bill-row')).toHaveCount(43);
    await invoiceSearch.press('Escape');
    await expect(page.locator('.bill-picker')).toBeHidden();
    await expect(page.locator('#debtor-form [name=match]')).toHaveValue('37');
    await page.getByLabel('Montant',{exact:true}).fill('90');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(source).toHaveText("90");
    await expect(page.locator('tfoot td')).toHaveText(["4'190","6'300","2'110","0"]);
    await expect(page.getByRole('searchbox')).toHaveValue('equipe');
    await expect(page.locator('.pages small')).toHaveText('Page 2');
    await expect(button('20')).toHaveAttribute('aria-pressed','true');
    await expect(button('Modifier les participants')).toHaveAttribute('aria-pressed','true');
    expect(await page.evaluate(() => scrollY)).toBe(y);
    await source.click();
    await page.getByLabel('Montant',{exact:true}).fill('70');
    await button('Annuler').click();
    await expect(source).toHaveText("90");
    await source.click();
    await expect(page.getByLabel('Montant',{exact:true})).toHaveValue('90');
    await page.keyboard.press('Escape');
    await expect(source).toBeFocused();
    expect(requests.some(address => address.includes('page=ops'))).toBe(false);
    await button('Modifier les participants').click();
    const receive = page.getByRole('link',{name:'Encaisser pour Équipe 37',exact:true});
    await receive.scrollIntoViewIfNeeded();
    const position = await receive.evaluate(a => a.getBoundingClientRect().top);
    await receive.click();
    await page.locator('.back').click();
    await expect(receive).toHaveText("60");
    await expect(page.getByRole('searchbox')).toHaveValue('equipe');
    await expect(page.locator('.pages small')).toHaveText('Page 2');
    await expect.poll(async () => Math.abs(await receive.evaluate(a => a.getBoundingClientRect().top) - position)).toBeLessThan(2);
    await receive.click();
    await page.locator('select[name=match]').selectOption('37');
    await page.getByLabel('Montant',{exact:true}).fill('20');
    await button('Enregistrer l’encaissement').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer l’encaissement').click();
    await expect(receive).toHaveText("40");
    await expect(page.getByRole('searchbox')).toHaveValue('equipe');
    await expect(page.locator('.pages small')).toHaveText('Page 2');
    await expect(button('20')).toHaveAttribute('aria-pressed','true');
    await expect.poll(async () => Math.abs(await receive.evaluate(a => a.getBoundingClientRect().top) - position)).toBeLessThan(2);
    await button('Encaissé').click();
    await expect(page.locator('th[aria-sort]')).toHaveAttribute('aria-sort','descending');
    await expect(page.getByRole('searchbox')).toHaveValue('equipe');
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Équipe 37');
    await button('Encaissé').click();
    await expect(page.locator('th[aria-sort]')).toHaveAttribute('aria-sort','ascending');
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Équipe 01');
    await button('Dû').click();
    await button('Dû').click();
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Équipe 37');
    await receive.click();
    await page.locator('.back').click();
    await expect(page.locator('th[aria-sort]')).toHaveText('Dû');
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Équipe 37');
    await button('Participation').click();
    await button('Participant').click();
    await button('Participant').click();
    await expect(page.locator('.debitors tbody tr').first()).toContainText('Équipe 42');
    expect(errors).toEqual([]);
  } finally {
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('recherche et tri des factures émises et reçues, tiers fixé depuis sa fiche', async ({page}) => {
  test.setTimeout(90000);
  const cwd = join(__dirname, '..');
  const directory = mkdtempSync(join(tmpdir(), 'msa-factures-'));
  const env = {...process.env, MSA_PORT:'18099', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const url = 'http://127.0.0.1:18099/';
  const goto = path => page.goto(url + '?p=1&page=' + path);
  const button = name => page.getByRole('button',{name,exact:true});
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('admin@example.invalid');
    await page.getByLabel('Mot de passe').fill('Test!123');
    await button('Créer mon compte administrateur').click();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require 'app/Accounts.php'; require 'app/Projects.php'; require 'app/Rates.php';
      $p = (new Accounts($storage))->projects(1);
      $id = $p->createProject('Factures');
      $p->addBudgetItem($id, 'Voyage', '3000');
      $key = fn () => bin2hex(random_bytes(16));
      foreach (['Stève'=>'120','Alix'=>'100','Stella'=>'100.50','Estelle'=>'9'] as $name => $value) {
          $p->saveParticipant($id, 0, $name, "m$value@example.invalid");
          $provider = $p->saveProvider($id, 0, $name, $value, 1, 'Trajet');
          $p->saveClaim($id, $provider, 0, 'invoice', $value, 'Trajet', '', '', $key());
      }
      $p->record($id, 'receive', 2, '20', Rates::today(), 'CHF', 'Trajet', $key(), null, false, '2');
      $p->record($id, 'spend', 1, '20', Rates::today(), 'CHF', 'Trajet', $key(), 2, false, '2');
    `],{env,cwd});
    for (const [tab,content] of [['overview','.cash'],['debitors','.debitors'],['creditors','.creditors'],
      ['ops','.ops-table'],['documents','.report-list'],['documents&report=budget','.budget']]) {
      await goto(tab);
      for (const width of [360,601,832,1024,1088,1280]) {
        await page.setViewportSize({width,height:780});
        const box = await page.locator(content).first().evaluate(el => {
          const rect = selector => document.querySelector(selector).getBoundingClientRect();
          const {left,right} = el.getBoundingClientRect();
          return {left,right,main:rect('main'),nav:rect('nav'),overflow:document.documentElement.scrollWidth > innerWidth};
        });
        const context = tab+' à '+width+' px';
        expect(box.overflow,context).toBe(false);
        if (width > 850) {
          expect(box.nav.right,context).toBeLessThanOrEqual(box.main.left);
          expect(box.nav.height,context).toBeGreaterThan(box.nav.width);
        } else {
          expect(box.nav.bottom,context).toBeLessThan(780);
          expect(box.nav.top,context).toBeGreaterThan(680);
        }
        if (width > 600) {
          expect(Math.abs(box.left - box.main.left),context).toBeLessThan(1);
          expect(Math.abs(box.right - box.main.right),context).toBeLessThan(1);
        }
      }
      await page.screenshot({path:test.info().outputPath('largeur-'+tab+'.png')});
    }
    for (const width of [360,1280]) {
      await page.setViewportSize({width,height:780});
      await goto('debitors');
      const widths = await page.locator('.debitors thead th').evaluateAll(cells => cells.map(c => c.offsetWidth));
      await page.screenshot({path:test.info().outputPath('colonnes-' + width + '.png')});
      expect(Math.min(widths[3], widths[4])).toBeGreaterThanOrEqual(45);
      expect(await page.locator('.ledger-table').evaluate(t => t.scrollWidth <= t.clientWidth)).toBe(true);
    }
    for (const [action,party,number] of [['receive','target','100003'],['spend','provider','100002']]) {
      await page.setViewportSize({width:action === 'receive' ? 360 : 1280,height:760});
      await goto(action);
      const picker = page.locator('.bill-picker');
      const rows = picker.locator('.bill-row');
      const search = picker.getByRole('searchbox');
      await button('Rechercher et trier').click();
      await expect(search).toBeFocused();
      await expect(rows).toHaveCount(4);
      await expect(rows.first()).toContainText(/Alix/i);
      await button('Nom').click();
      await expect(rows.first()).toContainText(/Stève/i);
      await button('Numéro').click();
      await expect(rows.first()).toContainText(/Stève/i);
      await button('Numéro').click();
      await expect(rows.first()).toContainText(/Estelle/i);
      await button('Montant').click();
      await expect(rows.first()).toContainText(/Estelle/i);
      await button('Montant').click();
      await expect(rows.first()).toContainText(/Stève/i);
      await page.screenshot({path:test.info().outputPath('tri-' + action + '.png')});
      for (const [query,expected] of [['ste',2],['"ste"',2],['100',4],['"100"',1],['100-120',3],
          ['100,50',1],['12',1],['101-119',0],['100000-100003',2],['"' + number + '"',1]]) {
        await search.fill(query);
        await expect(rows,query).toHaveCount(expected);
      }
      await expect(rows.first()).toContainText(/Alix/i);
      await expect(rows.first()).toContainText('Reste 80');
      await rows.first().click();
      await expect(picker).toBeHidden();
      await expect(page.locator('select[name=match]')).toHaveValue('2');
      await expect(page.locator('select[name=' + party + ']')).toHaveValue('2');
      await expect(page.locator('[name=amount]')).toHaveValue('80');
      await goto(action + '&' + party + '=2');
      await expect(page.locator('h1')).toContainText(/Alix/i);
      await expect(page.locator('select[name=' + party + ']')).toHaveCount(0);
      await expect(page.locator('select[name=match] option[data-party]')).toHaveCount(1);
      await page.screenshot({path:test.info().outputPath('fiche-' + action + '.png')});
      await button('Rechercher et trier').click();
      await expect(rows).toHaveCount(1);
      await rows.first().click();
      await expect(page.locator('[name=' + party + ']')).toHaveValue('2');
      const form = await page.locator('#payment').evaluate(f => Object.fromEntries(new FormData(f)));
      const response = await page.request.post(page.url(), {form:{...form,[party]:'1',match:'1'}});
      expect(await response.text()).toContain('Le tiers ne correspond pas');
    }
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require 'app/Accounts.php'; require 'app/Projects.php'; require 'app/Rates.php';
      $p = (new Accounts($storage))->projects(1);
      $key = fn () => bin2hex(random_bytes(16));
      $p->saveParticipant(1, 0, 'Alvis et associés', 'alvis@example.invalid');
      $p->saveClaim(1, 5, 0, 'invoice', '300', '', '', '', $key());
      $p->record(1, 'receive', 5, '250', '2025-12-16', 'CHF', '2e et 3e versement', $key(), null, false, '5');
      $p->record(1, 'receive', 1, '15', '2025-01-02', 'CHF', 'Sans facture', $key());
    `],{env,cwd});
    await goto('ops');
    const menu = page.locator('.new-doc');
    const party = page.getByLabel('Personne ou entreprise');
    await page.setViewportSize({width:360,height:810});
    await menu.locator('summary').click();
    await expect(menu.locator('h3:visible')).toHaveText(['Participants','Prestataires']);
    await expect(menu.locator('[data-param]:visible')).toHaveCount(6);
    await page.screenshot({path:test.info().outputPath('nouvelle-operation.png')});
    await party.selectOption('c2');
    await expect(menu.locator('h3:visible')).toHaveText('Prestataires');
    await expect(menu.getByText('Facture reçue')).toHaveAttribute('href', /provider=2/);
    await party.selectOption('d');
    await expect(menu.locator('h3:visible')).toHaveText('Participants');
    await expect(menu.getByText('Encaissement')).not.toHaveAttribute('href',/target=/);
    await party.selectOption('d5');
    await expect(menu.getByText('Encaissement')).toHaveAttribute('href',/target=5/);
    await party.selectOption('');
    await expect(menu.locator('h3:visible')).toHaveCount(2);
    await expect(menu.locator('[href*="provider="], [href*="person="], [href*="target="]')).toHaveCount(0);
    await menu.locator('summary').click();
    await page.getByLabel('Type de document').selectOption('receipt');
    await button('Rechercher').click();
    const names = page.locator('.doc-line th');
    const alvis = 'Alvis et associés';
    await expect(page.locator('.ops-table thead th')).toHaveText(['Qui','Quoi','Quand','Combien']);
    await expect(page.locator('th[aria-sort="descending"]')).toHaveText('Quand');
    await expect(names).toHaveText(['Alix',alvis,'Stève']);
    await button('Quand').click();
    await expect(names).toHaveText(['Stève',alvis,'Alix']);
    await button('Qui').click();
    await expect(names).toHaveText(['Alix',alvis,'Stève']);
    await button('Quoi').click();
    await expect(page.locator('.doc-kind').first()).toContainText('#100008');
    await button('Quoi').click();
    await expect(page.locator('.doc-kind').first()).toContainText('#100012');
    await button('Combien').click();
    await expect(names).toHaveText([alvis,'Alix','Stève']);
    const line = page.locator('.doc-line').first();
    await expect(line).toContainText('Encaissement #100011');
    await expect(line.getByRole('img',{name:'Lettré'})).toHaveText('é');
    await expect(line.locator('.op-matched')).toHaveCSS('border-radius','50%');
    await expect(line.locator('.op-matched')).toHaveCSS('font-weight','400');
    await expect(line.locator('time')).toHaveText('16.12.2025');
    await expect(line.locator('strong')).toHaveText("250");
    await expect(line.locator('summary')).toHaveAttribute('title', alvis + ' · Lettré');
    await expect(page.locator('.doc-line').last().locator('.op-matched')).toHaveCount(0);
    const fullName = page.locator('.op-details .movement-info > .op-full-name:first-child').first();
    await expect(fullName).toBeHidden();
    await line.locator('summary').click();
    await expect(page.locator('.op-details:visible')).toContainText('2e et 3e versement · Facture #100010');
    for (const width of [320,360,1280]) {
      await page.setViewportSize({width,height:920});
      expect(await page.locator('.journal').evaluate(t => t.scrollWidth <= t.clientWidth)).toBe(true);
      const name = line.locator('.op-name');
      await expect(name).toHaveCSS('white-space','nowrap');
      await expect(name).toHaveCSS('text-overflow','ellipsis');
      expect(await name.evaluate(el => el.clientWidth > 0
          && el.clientHeight <= Math.ceil(parseFloat(getComputedStyle(el).lineHeight)))).toBe(true);
      const clipped = width < 1280;
      expect(await name.evaluate(el => el.scrollWidth > el.clientWidth)).toBe(clipped);
      await expect(fullName).toBeVisible({visible:clipped});
      if (clipped) await expect(fullName).toHaveText(alvis);
      await expect(page.locator('.sizes .op-count')).toHaveText('3 opérations');
      expect(await page.locator('.sizes').evaluate(el => {
        const box = el.getBoundingClientRect();
        const first = el.querySelector('button').getBoundingClientRect();
        const count = el.querySelector('.op-count').getBoundingClientRect();
        return Math.abs(box.right - count.right) < 1
          && Math.abs(first.top + first.height / 2 - count.top - count.height / 2) < 1;
      })).toBe(true);
      await page.screenshot({path:test.info().outputPath('operations-'+width+'.png')});
    }
    await page.locator('.op-details:visible a').click();
    await page.locator('.back').click();
    await expect(page.locator('th[aria-sort="descending"]')).toHaveText('Combien');
    await expect(names).toHaveText([alvis,'Alix','Stève']);
    await goto('ops&edit=1&party=c1&kind=invoice');
    const dates = page.locator('.doc-line td:nth-child(3)');
    await expect(dates).toHaveText('—');
    await page.locator('.doc-line .op-trigger').click();
    await page.getByLabel('Échéance').fill('23.01.2027');
    await button('Enregistrer la facture').click();
    await expect(dates).toHaveText('23.01.2027');
    await expect(dates.locator('time')).toHaveAttribute('datetime','2027-01-23');
    await goto('ops&party=c1&kind=invoice');
    await page.locator('.doc-line summary').click();
    await expect(page.locator('.op-details')).toContainText('Date comptable');
    await expect(page.locator('.op-details')).not.toContainText('23.01.2027');
    expect(errors).toEqual([]);
  } finally {
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

async function checkDocumentCounts(page, container) {
  const counts = page.locator(container+' > .document-counts');
  await expect(counts).toBeVisible();
  expect(await counts.evaluate(row => {
    const card = row.parentElement;
    const box = card.getBoundingClientRect();
    const style = getComputedStyle(card);
    const left = box.left + card.clientLeft + parseFloat(style.paddingLeft);
    const bottom = box.bottom - parseFloat(style.borderBottomWidth) - parseFloat(style.paddingBottom);
    return Math.abs(row.querySelector('.app-icon').getBoundingClientRect().left - left) < 2
      && Math.abs(row.getBoundingClientRect().bottom - bottom) < 2;
  })).toBe(true);
}

test('devis, impression, pièces numérotées et justificatifs privés', async ({page}) => {
  test.setTimeout(210000);
  const directory = mkdtempSync(join(tmpdir(), 'msa-justificatifs-'));
  const port = '18097';
  const url = 'http://127.0.0.1:' + port + '/';
  const cwd = join(__dirname,'..');
  const env = {...process.env, MSA_PORT:port, MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const button = name => page.getByRole('button',{name,exact:true});
  const link = name => page.getByRole('link',{name,exact:true});
  const heading = name => page.getByRole('heading',{name,exact:true});
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const email = 'owner@example.invalid';
  const file = page.locator('input[name=attachment]');
  const sql = query => execFileSync('php',['-r','require "bootstrap.php"; echo (new PDO("sqlite:$storage/msa.sqlite"))->query($argv[1])->fetchColumn();',query],{cwd,env,encoding:'utf8'});
  const goto = path => page.goto(url + '?p=1&page=' + path);
  const checkAttachment = async type => {
    for (const width of [320,360,440,441,850,1280]) {
      await page.setViewportSize({width,height:780});
      await page.screenshot({path:test.info().outputPath(type+'-statut-'+width+'.png')});
      expect(await page.locator('.journal').evaluate(t => t.scrollWidth <= t.clientWidth)).toBe(true);
      const layout = await page.locator('.piece-kind').evaluate(cell => {
        const rect = selector => cell.querySelector(selector).getBoundingClientRect();
        const box = cell.getBoundingClientRect();
        const style = getComputedStyle(cell);
        const dot = rect('.op-invoice, .op-decision');
        const icon = rect('.view-file');
        const date = cell.nextElementSibling.querySelector('time').getBoundingClientRect();
        return {
          singleLine: box.height - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom) < 1.5 * parseFloat(style.lineHeight),
          centered: [icon,dot].every(r => Math.abs(r.top + r.height / 2 - box.top - box.height / 2) < 3),
          separated: icon.left >= box.left && icon.right < rect('.op-number').left && dot.right < date.left,
          typeHidden: rect('.piece-type').width <= 1 && !cell.querySelector('.invoice-short')?.offsetWidth,
        };
      });
      expect(layout,type+' à '+width+' px').toEqual({singleLine:true,centered:true,separated:true,typeHidden:true});
      await expect(page.locator('.piece-kind')).toContainText(type === 'devis' ? 'reçu' : 'reçue');
    }
    await page.setViewportSize({width:360,height:760});
  };
  const checkViewerWidth = async type => {
    const media = page.locator('.viewer-page '+type);
    for (const [width,height] of [[320,700],[760,360],[360,760]]) {
      await page.setViewportSize({width,height});
      await expect.poll(()=>media.evaluate(el => el.getBoundingClientRect().width)).toBe(width);
      expect(await media.evaluate(el=>el.parentElement.scrollWidth <= el.parentElement.clientWidth)).toBe(true);
      if (width > height) {
        expect(await media.evaluate(el=>el.parentElement.scrollHeight > el.parentElement.clientHeight)).toBe(true);
      }
      await expect(button('Fermer le justificatif')).toBeInViewport();
    }
    await page.screenshot({path:test.info().outputPath('justificatif-'+type+'.png')});
  };
  const checkRemoval = async (type,width) => {
    await page.setViewportSize({width,height:760});
    const field = page.locator('.attachment');
    const remove = field.getByRole('checkbox',{name:'Retirer le justificatif'});
    const row = field.locator('.remove-file');
    await expect(remove).not.toBeChecked();
    await expect(field.locator('.removal-note')).toBeHidden();
    await field.screenshot({path:test.info().outputPath(type+'-retrait-'+width+'.png')});
    expect(await row.evaluate(el => {
      const r = el.getBoundingClientRect(), box = el.querySelector('input').getBoundingClientRect();
      return r.height >= 44 && r.height < 55 && el.scrollWidth <= el.clientWidth && box.width >= 16 && box.width <= 24
        && Math.abs(box.top + box.height / 2 - r.top - r.height / 2) < 1;
    })).toBe(true);
    await row.click();
    await expect(remove).toBeChecked();
    await expect(field.locator('.removal-note')).toBeVisible();
    await field.screenshot({path:test.info().outputPath(type+'-retrait-coché-'+width+'.png')});
    await remove.press('Space');
    await expect(remove).not.toBeChecked();
    await page.setViewportSize({width:360,height:760});
  };
  const issuer = 'Association du Lac';
  const address = 'Rue du Lac 9\n1000 Lausanne';
  const phone = '+41 21 000 00 00';
  const payment = 'Voyage & Culture\nIBAN CH00 0000 0000 0000 0000 0';
  const checkBilling = (content, label) => {
    for (const value of [issuer, ...address.split('\n')]) {
      if (label === 'devis-emis' || label === 'facture-emise') expect(content).toContain(value);
      else expect(content).not.toContain(value);
    }
    for (const value of ['Tél. '+phone, ...payment.split('\n')]) {
      if (label === 'facture-emise') expect(content).toContain(value);
      else expect(content).not.toContain(value);
    }
  };
  const print = async (text, contact, label, total) => {
    await page.getByRole('status').getByRole('link',{name:'Imprimer',exact:true}).click();
    await expect(page.locator('.paper')).toContainText(text);
    await expect(page.locator('.paper')).toContainText(contact);
    if (total) await expect(page.locator('.paper-total dd')).toHaveText(total);
    if (label === 'facture-recue') await expect(page.locator('.paper')).toContainText('Contre-valeur 540 CHF');
    await expect(page.locator('body')).not.toContainText('Confidentiel');
    await expect(page.locator('.paper')).not.toContainText('@');
    await expect(page.locator('[data-prints]')).toHaveText('0');
    await checkDocumentCounts(page, '.paper');
    const issued = label === 'devis-emis' || label === 'facture-emise';
    if (issued) await expect(page.locator('[data-emails]')).toHaveText('0');
    else await expect(page.locator('[data-emails]')).toHaveCount(0);
    if (label === 'devis-recu' || label === 'facture-recue') {
      await expect(page.locator('#paper-title .view-file')).toBeVisible();
      await expect(page.locator('#paper-title .piece-type')).toBeHidden();
    }
    await page.emulateMedia({media:'print'});
    await expect(page.locator('#paper-title .view-file')).toBeHidden();
    await expect(page.locator('.document-counts')).toBeHidden();
    await expect(page.locator('#paper-title')).toContainText(text,{useInnerText:true});
    await expect(page.locator('header')).toBeHidden();
    await expect(page.locator('.report-tools')).toBeHidden();
    const printed = await page.pdf({format:'A4'});
    expect(printed.length).toBeGreaterThan(5000);
    checkBilling(execFileSync('pdftotext',['-','-'],{input:printed,encoding:'utf8'}), label);
    if (label==='facture-emise') writeFileSync(test.info().outputPath('facture-impression.pdf'),printed);
    await page.emulateMedia({media:'screen'});
    await expect(page.locator('[data-prints]')).toHaveText('1');
    await page.screenshot({path:test.info().outputPath(label+'.png'), fullPage:true});
    if (issued) {
      const filename = label === 'devis-emis' ? 'devis-12.pdf' : 'facture-100011.pdf';
      const mailbox = join(directory,'mail-test',filename+'.eml');
      await button('Envoyer').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog).toContainText('test10@example.invalid');
      await expect(dialog).toContainText(filename);
      await dialog.getByLabel('Message').fill('Bonjour, voici votre document demandé.');
      await page.screenshot({path:test.info().outputPath('envoi-'+label+'.png')});
      const payload = await dialog.locator('form').evaluate(form=>Object.fromEntries(new FormData(form)));
      expect(existsSync(mailbox)).toBe(false);
      await button('Confirmer l’envoi').click();
      await expect(page.getByRole('status')).toContainText('Aucun envoi externe');
      await expect(page.locator('[data-prints]')).toHaveText('1');
      await expect(page.locator('[data-emails]')).toHaveText('1');
      const raw = readFileSync(mailbox,'utf8');
      expect(raw).toContain('To: test10@example.invalid');
      expect(raw).toContain('filename="'+filename+'"');
      const parts = [...raw.matchAll(/Content-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+/=\r\n]+)/g)]
          .map(m=>Buffer.from(m[1],'base64'));
      expect(parts).toHaveLength(2);
      expect(parts[0].toString()).toContain('document demandé');
      checkBilling(parts[0].toString(), label);
      expect(parts[0].toString()).not.toContain('Confidentiel');
      const pdf = test.info().outputPath(filename);
      writeFileSync(pdf,parts[1]);
      const contents = execFileSync('pdftotext',[pdf,'-'],{encoding:'utf8'});
      expect(contents).toContain(text);
      expect(contents).toContain(contact);
      expect(contents).not.toMatch(/Confidentiel|@/);
      expect(contents).toContain(label==='devis-emis' ? '100 EUR' : '60 CHF');
      checkBilling(contents, label);
      const replay = await page.request.post(page.url(),{form:{...payload,message:'Autre message'}});
      expect(await replay.text()).toContain('Envoi expiré');
      expect(readFileSync(mailbox,'utf8')).toBe(raw);
      await page.reload();
      await expect(page.locator('[data-emails]')).toHaveText('1');
      await expect(page.locator('[data-prints]')).toHaveText('1');
      const viewport = page.viewportSize();
      for (const width of [360,1280]) {
        await page.setViewportSize({width,height:760});
        await page.evaluate(()=>window.scrollTo(0,document.documentElement.scrollHeight));
        await checkDocumentCounts(page, '.paper');
        await page.screenshot({path:test.info().outputPath('compteurs-'+label+'-'+width+'.png')});
      }
      await page.setViewportSize(viewport);
      await page.evaluate(()=>window.dispatchEvent(new Event('beforeprint')));
      await expect(page.locator('[data-prints]')).toHaveText('2');
    } else {
      await expect(button('Envoyer')).toHaveCount(0);
    }
    await link('‹ Retour').click();
  };
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:360,height:760});
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill(email);
    await page.getByLabel('Mot de passe').fill('Test!Compta1');
    await button('Créer mon compte administrateur').click();
    await expect(heading('Mes activités')).toBeVisible();
    const data = {admin:{name:'Admin', username:'admin', email}, name:'Voyage', fee:450, budget:{Logement:800},
      participants:Array.from({length:11},(_,i)=>({name:'Test '+(i+1),email:'test'+i+'@example.invalid'}))};
    execFileSync('php',['bin/import-project.php'],{cwd,env,input:JSON.stringify(data)});
    execFileSync('php',['-r',`
      require 'bootstrap.php';require "$app/Accounts.php";require "$app/Projects.php";require "$app/Rates.php";
      $p=(new Accounts($storage))->projects(1);
      $p->saveParticipant(1,11,'Test 11','','Rue des Tests','Confidentiel');
      $p->addBudgetItem(1,'Excursions','500','income',accountNumber:'3100');
      $p->addBudgetItem(1,'Séjours','5000','income','called',accountNumber:'3000');
      $p->saveProvider(1,0,'Auberge','',1,'','','Lausanne','Confidentiel');
      $db = new PDO("sqlite:$storage/msa.sqlite");
      new Rates($db);
      $db->prepare("INSERT INTO fx_daily VALUES (?, ?, 95000000, 80000000)")->execute([Rates::today(), Rates::today()]);
      $db->exec("INSERT INTO fx_daily VALUES ('2025-12-15','2025-12-15',90000000,80000000),
          ('2025-12-16','2025-12-16',95000000,80000000)");
    `],{cwd,env});
    await goto('settings');
    const billing = page.locator('.billing-settings');
    await billing.getByLabel('Nom de l’émetteur').fill(issuer);
    await billing.getByLabel('Adresse de l’émetteur').fill(address);
    await billing.getByLabel('Téléphone').fill(phone);
    await billing.getByLabel('Coordonnées de paiement').fill(payment);
    await button('Enregistrer la configuration').click();
    await expect(page.getByRole('status')).toContainText('Configuration enregistrée');
    await expect(billing.getByLabel('Adresse de l’émetteur')).toHaveValue(address);
    await expect(billing.getByLabel('Nom de l’émetteur')).toHaveValue(issuer);
    await expect(billing.getByLabel('Téléphone')).toHaveValue(phone);
    await expect(billing.getByLabel('Coordonnées de paiement')).toHaveValue(payment);
    await billing.screenshot({path:test.info().outputPath('coordonnees.png')});
    await goto('debitors');
    await expect(page.locator('.party-actions')).toHaveCount(0);
    for (const width of [320, 360, 390, 560, 561, 1280]) {
      await page.setViewportSize({width,height:760});
      const nav = await page.locator('nav').evaluate(el => ({
        width:el.clientWidth, content:el.scrollWidth, right:el.lastElementChild.getBoundingClientRect().right
      }));
      expect(nav.content, 'Onglets à '+width+' px').toBeLessThanOrEqual(nav.width);
      expect(nav.right).toBeLessThan(width);
    }
    await page.setViewportSize({width:360,height:760});
    await button('Modifier les participants').click();
    await expect(link('+ Ajouter')).toBeVisible();
    await expect(link('+ Devis')).toHaveCount(0);
    await goto('ops');
    await page.locator('.new-doc summary').click();
    await link('Devis émis').click();
    await expect(heading('Ajouter un devis')).toBeVisible();
    await page.locator('[name=person]').selectOption('11');
    await expect(page.getByLabel('Date de réception')).toHaveCount(0);
    await expect(file).toHaveCount(0);
    await page.getByLabel('Montant devisé').fill('100');
    await expect(page.getByLabel('Devise')).toHaveValue('CHF');
    await page.getByLabel('Devise').selectOption('EUR');
    await page.getByLabel('Libellé').fill('Excursion');
    await button('Enregistrer le devis').click();
    await expect(page.getByRole('status').getByRole('link',{name:'Envoyer',exact:true})).toHaveAttribute('href', /send=1/);
    await print('Devis n° 12','Rue des Tests','devis-emis','100.- EUR');
    await goto('debitors');
    await expect(page.locator('tfoot td')).toHaveText(["0","4'950","4'950","0"]);
    await goto('ops&kind=quote&party=d11');
    await expect(page.locator('.doc-line strong')).toHaveText("95");
    await expect(page.getByRole('img',{name:'En attente'})).toHaveCSS('color','rgb(224, 120, 11)');
    await expect(page.locator('.op-file')).toHaveCount(0);
    await page.locator('.doc-line').click();
    await link('Envoyer').click();
    await expect(page.getByRole('dialog')).toContainText('test10@example.invalid');
    await button('Annuler').click();
    await goto('claim&person=11&doc=12');
    await expect(heading('Modifier un devis')).toBeVisible();
    await expect(page.getByLabel('Devise')).toHaveValue('EUR');
    await page.getByLabel('Devise').selectOption('CHF');
    await button('Enregistrer le devis').click();
    await expect(page).toHaveURL(/page=debitors/);
    expect(sql('SELECT currency FROM debtor_documents WHERE id=12')).toBe('CHF');
    await goto('documents&report=budget');
    const revenue = page.locator('table[aria-labelledby=budget-3]');
    const excursion = revenue.locator('tbody tr').filter({hasText:'Excursions'}).locator('td');
    await expect(revenue.locator('thead th')).toHaveText(['Poste','Collecté','Devis','Budget','Écart']);
    await expect(revenue.locator('tfoot td')).toHaveText(["0","0","5'500","5'500"]);
    await link('Devis pour 3100 · Excursions').click();
    await expect(link('‹ Budget')).toBeVisible();
    await expect(page.getByLabel('Poste de revenu').locator('option:checked')).toHaveText('3100 · Excursions');
    await page.locator('[name=person]').selectOption('11');
    await page.getByLabel('Montant devisé').fill('150');
    await page.getByLabel('Devise').selectOption('EUR');
    await page.getByText('Accepté',{exact:true}).click();
    await button('Enregistrer le devis').click();
    await expect(page).toHaveURL(/report=budget&row=/);
    await expect(excursion).toHaveText(["0","143","500","500"]);
    await expect(revenue.locator('tfoot td')).toHaveText(["0","143","5'500","5'500"]);
    await page.screenshot({path:test.info().outputPath('budget-devis-emis.png'),fullPage:true});
    await button('Composer').click();
    await page.locator('#layout-source').fill('Élèves (net): 3000 - 3099\nAutres produits : 3100-3999');
    await button('Enregistrer la composition').click();
    await expect(page.locator('.report h3')).toHaveText(['Élèves (net)','Autres produits','Prévisions']);
    await expect(page.locator('.budget tbody th')).toHaveText(['3000 · Séjours','3100 · Excursions']);
    await expect(page.locator('.report dd')).toHaveText(["5'500"]);
    await expect(page.locator('.budget tfoot td')).toHaveText(["0","0","5'000","5'000","0","143","500","500"]);
    await page.emulateMedia({media:'print'});
    await expect(page.locator('.budget')).toHaveCount(2);
    await expect(page.locator('.report')).not.toContainText('Logement');
    await page.emulateMedia({media:'screen'});
    await page.screenshot({path:test.info().outputPath('budget-deux-rubriques.png'),fullPage:true});
    await button('Modifier le budget').click();
    await link('Devis pour 3100 · Excursions').click();
    await expect(page.locator('.document')).toHaveCount(1);
    await expect(page.locator('.doc-line strong')).toHaveText("143");
    await page.locator('.doc-line').click();
    await expect(page.getByLabel('Poste de revenu').locator('option:checked')).toHaveText('3100 · Excursions');
    await goto('debitors&row=11');
    await button('Modifier les participants').click();
    const charge = link('Participation de Test 11');
    await expect(charge).toHaveAttribute('href','?p=1&page=claim&person=11&doc=11&edit=1&from=ops');
    await page.waitForLoadState('domcontentloaded');
    await charge.click();
    await expect(heading('Modifier la facture')).toBeVisible();
    await expect(page.locator('.debtor-sheet')).toContainText('100010');
    await expect(page.getByRole('dialog').getByRole('link',{name:'Imprimer'})).toBeVisible();
    await page.screenshot({path:test.info().outputPath('facture-modal.png')});
    await page.getByLabel('Montant facturé').fill('440');
    await button('Enregistrer la facture').click();
    await expect(charge).toHaveText("440");
    await button('Modifier les participants').click();
    await charge.click();
    await expect(heading('Ajouter une facture')).toBeVisible();
    await expect(page.locator('select[name=kind],input[name=status],input[name=attachment]')).toHaveCount(0);
    await page.getByLabel('Montant facturé').fill('60');
    await page.getByLabel('Libellé').fill('Repas');
    await button('Enregistrer la facture').click();
    await print('Facture n° 100011','Rue des Tests','facture-emise');
    await button('Modifier les participants').click();
    await charge.click();
    await expect(page.locator('.debtor-sheet .doc-line')).toHaveCount(2);
    await page.locator('.debtor-sheet .doc-line').filter({hasText:'Repas'}).click();
    await page.getByLabel('Montant facturé').fill('65');
    await button('Enregistrer la facture').click();
    await expect(page.getByRole('dialog')).toBeHidden({timeout:15000});
    await expect(charge).toHaveText("505");
    await actorsTab(page, 'Prestataires');
    await expect(page.locator('tbody tr')).toHaveCount(0);
    await page.getByRole('button',{name:/Fiches sans montant dû/}).click();
    await expect(page.locator('.budget-hint')).toHaveText('Sélectionner Dû ou Échu pour un versement, Facturé pour une facture.');
    await expect(page.locator('main')).not.toContainText('Les totaux incluent les factures connues');
    await link('+ Devis').click();
    await expect(heading('Ajouter un devis')).toBeVisible();
    await page.locator('[name=provider]').selectOption('1');
    await page.getByLabel('Poste du budget').selectOption('1');
    await page.getByLabel('Montant devisé').fill('650');
    await page.getByLabel('Devise').selectOption('EUR');
    await expect(page.getByText(/au cours OFDF/)).toBeVisible();
    const received = page.getByLabel('Date de réception');
    await expect(received).toHaveValue(/^\d{2}\.\d{2}\.\d{4}$/);
    await received.fill('15.12.2025');
    await received.press('Tab');
    await page.screenshot({path:test.info().outputPath('date-devis.png'),fullPage:true});

    const fixture = await page.context().newPage();
    const image = await fixture.evaluate(() => {
      const canvas = document.createElement('canvas');
      canvas.width=1450;canvas.height=1850;
      const ctx=canvas.getContext('2d');
      const pixels=ctx.createImageData(canvas.width, canvas.height);
      for (let i=0;i<pixels.data.length;i+=4) {
        const gray=((i*1234567)>>>10)%256;
        pixels.data.set([gray,gray,gray,255],i);
      }
      ctx.putImageData(pixels,0,0);
      ctx.fillStyle='white';ctx.fillRect(0,0,canvas.width,300);
      ctx.fillStyle='black';ctx.font='80px sans-serif';ctx.fillText('Justificatif',100,180);
      const src=canvas.toDataURL('image/jpeg',.98);
      document.body.innerHTML='<img style="width:670px" src="'+src+'"><p style="break-before:page">Deuxième page</p>';
      return src.split(',')[1];
    });
    await fixture.locator('img').evaluate(img=>img.decode());
    const jpeg = Buffer.from(image,'base64');
    const pdf = await fixture.pdf({format:'A4'});
    await fixture.close();
    expect(jpeg.length).toBeGreaterThan(500000);
    expect(pdf.length).toBeGreaterThan(500000);
    await file.setInputFiles({name:'photo.jpg',mimeType:'image/jpeg',buffer:jpeg});
    await expect(page.locator('#file-info')).toContainText('→',{timeout:35000});
    await button('Enregistrer le devis').click();
    await expect(page).toHaveURL(/page=creditors/);
    expect(Number(sql('SELECT length(content) FROM received_attachments WHERE quote_id=1'))).toBeGreaterThan(0);
    await print('Devis reçu','Lausanne','devis-recu','650.- EUR');
    await link('Opérations').click();
    await page.getByLabel('Rechercher une opération').fill('Auberge EUR');
    await button('Rechercher').click();
    await expect(page.locator('.document')).toHaveCount(1);
    await expect(page.locator('.sizes .op-count')).toHaveText('1 opération');
    await expect(page.locator('.doc-line time')).toHaveText('15.12.2025');
    await expect(page.locator('.doc-line strong')).toHaveText("585");
    await expect(page.getByRole('img',{name:'En attente'})).toBeVisible();
    await expect(page.getByRole('img',{name:'Justificatif joint'})).toBeVisible();
    await checkAttachment('devis');
    await expect(page.locator('.view-file')).toHaveAttribute('type',/^image\//);
    await page.locator('.view-file').click();
    await expect(page.locator('.viewer-page img')).toBeVisible();
    await page.locator('.viewer-page img').evaluate(el=>el.decode());
    await checkViewerWidth('img');
    await button('Fermer le justificatif').click();
    await expect(page.locator('.file-viewer')).toBeHidden();
    await expect(page.getByLabel('Rechercher une opération')).toHaveValue('Auberge EUR');
    await page.locator('.doc-line').click();
    await link('Modifier').click();
    await expect(heading('Modifier un devis')).toBeVisible();
    await expect(page.getByLabel('Devise')).toHaveValue('EUR');
    await expect(received).toHaveValue('15.12.2025');
    await checkRemoval('devis',320);
    await checkRemoval('devis',1280);
    await link('Imprimer').click();
    await expect(page.locator('.paper-total dd')).toHaveText('650.- EUR');
    await expect(page.locator('.paper time')).toHaveText('15.12.2025');
    await expect(link('Justificatif').locator('.app-icon')).toBeVisible();
    for (const width of [1280,360]) {
      await page.setViewportSize({width,height:760});
      await page.screenshot({path:test.info().outputPath(width === 360 ? 'justificatif-mobile.png' : 'justificatif-desktop.png')});
      expect(await link('Justificatif').evaluate(link => {
        const box = link.getBoundingClientRect(), bar = link.parentNode.getBoundingClientRect();
        return Math.abs(box.left + box.width/2 - bar.left - bar.width/2) < 1 && parseFloat(getComputedStyle(link).borderWidth) > 0;
      })).toBe(true);
    }
    await link('Justificatif').click();
    await expect(page.locator('.viewer-page img')).toBeVisible();
    await button('Fermer le justificatif').click();
    await expect(link('Modifier')).toBeVisible();
    await link('‹ Retour').click();
    await expect(link('‹ Opérations')).toHaveAttribute('href','?p=1&page=ops&resume=1');
    await expect(received).toHaveValue('15.12.2025');
    await received.fill('16.12.2025');
    await page.getByText('Accepté', {exact:true}).click();
    await button('Enregistrer le devis').click();
    await expect(page).toHaveURL(/page=ops&resume=1/);
    await expect(page.locator('.doc-line strong')).toHaveText("618");
    await expect(page.locator('.doc-line time')).toHaveText('16.12.2025');
    await expect(page.getByRole('img',{name:'Accepté'})).toBeVisible();
    await expect(page.getByRole('img',{name:'Justificatif joint'})).toBeVisible();
    await page.locator('.doc-line').click();
    await expect(page.locator('.movement-info')).toContainText('Montant exact · 617.50');
    await expect(page.locator('.op-details:visible').getByRole('link',{name:'Imprimer'}).locator('svg[aria-hidden="true"]')).toBeVisible();
    await expect(page.locator('.journal')).not.toContainText(/CHF|EUR|USD/);
    await page.screenshot({path:test.info().outputPath('operations-devis.png'),fullPage:true});
    await actorsTab(page, 'Prestataires');
    await page.getByRole('button',{name:/Fiches sans montant dû/}).click();
    await link('Factures de AUBERGE').click();
    await page.getByLabel('Montant facturé').fill('600');
    await page.getByLabel('Devise').selectOption('EUR');
    await received.fill('15.12.2025');
    await received.press('Tab');
    await page.screenshot({path:test.info().outputPath('facture-devise.png'),fullPage:true});
    const invoiceDue = page.getByLabel('Échéance');
    await expect(invoiceDue).toHaveAttribute('placeholder','jj.mm.aaaa');
    await invoiceDue.fill('15.12.2030');
    await invoiceDue.press('Tab');
    await file.setInputFiles({name:'justificatif.pdf',mimeType:'application/pdf',buffer:pdf});
    await expect(page.locator('#file-info')).toContainText('→',{timeout:60000});
    await expect(invoiceDue).toHaveValue('15.12.2030');
    await button('Enregistrer la facture').click();
    await expect(page.getByRole('status')).toBeVisible();
    expect(sql('SELECT due_on FROM invoices WHERE id=1')).toBe('2030-12-15');
    await print('Facture reçue n° 100012','Lausanne','facture-recue','600.- EUR');
    const pdfRequests = [];
    page.on('request', next => {
      if (next.url().includes('attachment=1') || next.url().includes('asset=pdfjs-js')) pdfRequests.push(next.url());
    });
    const previews = [];
    page.on('response', response => {
      if (response.url().includes('preview=1')) previews.push(response);
    });
    await goto('ops&kind=invoice&party=c1');
    await expect(page.locator('.doc-line strong')).toHaveText('540');
    await expect.poll(()=>pdfRequests.filter(u=>u.includes('asset=pdfjs-js')).length).toBe(1);
    expect(pdfRequests.filter(u=>u.includes('attachment=1'))).toHaveLength(0);
    await expect(page.locator('.view-file')).toHaveAttribute('type','application/pdf');
    await page.locator('.view-file').click();
    await expect(page.locator('.viewer-page canvas')).toBeVisible({timeout:15000});
    expect(await page.locator('.viewer-page canvas').evaluate(c=>c.width)).toBeLessThanOrEqual(2 * page.viewportSize().width);
    await checkViewerWidth('canvas');
    await button('Page suivante').click();
    await expect(page.locator('.viewer-page canvas')).toHaveAttribute('aria-label','Page 2');
    await page.goBack();
    await expect(page.locator('.file-viewer')).toBeHidden();
    await page.locator('.view-file').click();
    await expect(page.locator('.viewer-page canvas')).toHaveAttribute('aria-label','Page 1');
    await button('Fermer le justificatif').click();
    await expect(page.locator('.file-viewer')).toBeHidden();
    expect(pdfRequests.filter(u=>u.includes('asset=pdfjs-js'))).toHaveLength(1);
    expect(pdfRequests.filter(u=>u.includes('attachment=1'))).toHaveLength(2);
    expect(previews.map(r=>r.status())).toEqual([200,304]);
    expect(previews[0].headers()['cache-control']).toContain('no-store');
    expect(previews[1].request().headers()['if-none-match']).toBe(previews[0].headers().etag);
    await expect(page.getByRole('img',{name:'Justificatif joint'})).toBeVisible();
    await expect(page.locator('.op-decision')).toHaveCount(0);
    await expect(page.getByRole('img',{name:'Facture ouverte'})).toBeVisible();
    await expect(page.locator('.doc-line time')).toHaveText('15.12.2030');
    await checkAttachment('facture');
    await page.locator('.doc-line').click();
    await expect(page.locator('.op-details:visible').getByRole('link',{name:'Imprimer'}).locator('svg[aria-hidden="true"]')).toBeVisible();
    await link('Imprimer').click();
    await expect(page.locator('.paper')).toContainText('Facture reçue n° 100012');
    await link('Justificatif').click();
    await expect(page.locator('.viewer-page canvas')).toBeVisible();
    await button('Fermer le justificatif').click();
    await link('Modifier').click();
    await expect(link('Justificatif')).toBeVisible();
    await checkRemoval('facture',360);
    await checkRemoval('facture',1280);
    const download = await page.getByRole('link',{name:/Télécharger le PDF/}).getAttribute('href');
    const response = await page.request.get(url+download);
    const bytes = await response.body();
    expect(bytes.length).toBeLessThanOrEqual(500000);
    expect(bytes.subarray(0,5).toString()).toBe('%PDF-');
    const pages = buffer => execFileSync('pdfinfo',['-'],{input:buffer,encoding:'utf8'}).match(/Pages:\s+(\d+)/)[1];
    expect(pages(bytes)).toBe(pages(pdf));
    expect(execFileSync('pdftotext',['-','-'],{input:bytes,encoding:'utf8'})).toContain('Deuxième page');
    const replacement = {name:'faux.pdf',mimeType:'application/pdf',buffer:Buffer.from('invalid')};
    await file.setInputFiles(replacement);
    await page.getByLabel('Retirer le justificatif').check();
    await expect(file).toHaveValue('');
    await file.setInputFiles(replacement);
    await expect(page.getByLabel('Retirer le justificatif')).not.toBeChecked();
    await button('Enregistrer la facture').click();
    await expect(page.getByRole('alert')).toContainText('Choisissez un PDF');
    expect((await (await page.request.get(url+download)).body()).equals(bytes)).toBe(true);
    await goto('invoice&provider=1&doc=1&edit=1&from=ops');
    await expect(page.getByLabel('Devise')).toHaveValue('EUR');
    await expect(received).toHaveValue('15.12.2025');
    await expect(page.getByLabel('Montant facturé')).toHaveValue('600');
    await page.getByLabel('Devise').selectOption('CHF');
    await page.getByLabel('Retirer le justificatif').check();
    await button('Enregistrer la facture').click();
    await expect(page).toHaveURL(/page=ops&resume=1/);
    await expect(page.locator('.doc-line')).toHaveCount(1);
    await expect(page.locator('.op-file')).toHaveCount(0);
    await expect(page.locator('.doc-line strong')).toHaveText('600');
    await goto('claim&person=11&doc=11&print=1');
    await expect(page.locator('.paper')).toContainText('100010');
    await expect(page.locator('.paper')).toContainText('440.- CHF');
    expect((await page.request.get(url+'?p=1&page=claim&person=1&doc=11&print=1')).status()).toBe(404);
    await goto('receive&target=11');
    await expect(page.getByLabel('Poste de revenu').locator('option:checked')).toHaveText('3000 · Séjours');
    await page.locator('#bill-match').selectOption('11');
    await page.getByLabel('Montant',{exact:true}).fill('120');
    await button('Enregistrer l’encaissement').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer l’encaissement').click();
    await goto('documents&report=budget');
    await expect(page.locator('.budget tfoot td')).toHaveText(["120","0","5'000","4'880","0","143","500","500"]);
    await link('Collecté pour 3000 · Séjours').click();
    await expect(page.locator('.document')).toHaveCount(1);
    await expect(page.locator('.doc-kind')).toContainText('Encaissement');
    await expect(page.locator('.doc-line strong')).toHaveText("120");
    await goto('documents&report=plan');
    await expect(page).toHaveURL(/page=settings&report=plan/);
    expect(errors).toEqual([]);
    expect(readFileSync(join(directory,'server-'+port+'.log'),'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    try {run('stop');} finally {rmSync(directory,{force:true,recursive:true});}
  }
});

test('dates abrégées, calendrier suisse et dates impossibles', async ({ page }) => {
  await page.clock.setFixedTime(new Date('2026-12-19T12:00:00Z'));
  await page.setContent('<form><label>Échéance<input type="date" name="due"></label><label>Date<input type="date" name="date" max="2026-12-19" required></label><button>Enregistrer</button></form>');
  await page.addScriptTag({path:join(__dirname,'../app/calendar.js')});
  const due = page.getByLabel('Échéance');
  const date = page.getByLabel('Date',{exact:true});
  const value = input => input.evaluate(field => new FormData(field.form).get(field.name));
  const valid = input => input.evaluate(field => field.checkValidity());
  for (const [short,full,iso] of [
    ['31.10','31.10.2026','2026-10-31'], ['31','31.12.2026','2026-12-31'],
    ['4','04.12.2026','2026-12-04'], ['4/2','04.02.2026','2026-02-04'],
    ['29.02.2024','29.02.2024','2024-02-29'], ['2025-01-01','01.01.2025','2025-01-01'],
  ]) {
    await due.fill(short);
    expect(await value(due)).toBe(iso);
    await due.press('Tab');
    await expect(due).toHaveValue(full);
    expect(await valid(due)).toBe(true);
  }
  await date.fill('31');
  await date.press('Tab');
  await expect(date).toHaveValue('31.12.2026');
  expect(await valid(date)).toBe(false);
  await page.evaluate(() => document.querySelector('form').addEventListener('submit', e => {
    e.preventDefault();
    document.body.dataset.submitted = new FormData(e.target).get('date');
  }));
  await date.fill('31.10');
  await date.press('Enter');
  await expect(page.locator('body')).toHaveAttribute('data-submitted','2026-10-31');
  await page.clock.setFixedTime(new Date('2026-03-31T22:30:00Z'));
  for (const invalid of ['31','31.04','29.02','0','12.13']) {
    await due.fill(invalid);
    await due.press('Tab');
    await expect(due).toHaveValue(invalid);
    expect(await valid(due)).toBe(false);
  }
  await due.fill('30');
  await page.getByRole('button',{name:'Ouvrir le calendrier'}).first().click();
  await expect(page.getByRole('dialog').locator('[aria-pressed=true]')).toHaveText('30');
  await page.keyboard.press('Escape');
  await expect(due).toHaveValue('30.04.2026');
  await due.fill('');
  expect(await valid(due)).toBe(true);
  expect(await value(due)).toBe('');
  await page.clock.setFixedTime(new Date('2027-12-31T23:15:00Z'));
  await page.evaluate(() => {
    const box = document.createElement('dialog');
    box.innerHTML = '<form><label>Date en fenêtre<input name="date" type="date"></label></form>';
    document.body.append(box);
    setupDateField(box.querySelector('input'));
    box.showModal();
  });
  const modalDate = page.getByLabel('Date en fenêtre');
  await modalDate.fill('1');
  expect(await value(modalDate)).toBe('2028-01-01');
  await modalDate.fill('29.2');
  await modalDate.press('Tab');
  await expect(modalDate).toHaveValue('29.02.2028');
});

test('versions du budget, exercice et consultation des pièces depuis un extrait', async ({page}) => {
  test.setTimeout(160000);
  page.setDefaultTimeout(10000);
  const cwd = join(__dirname,'..');
  const directory = mkdtempSync(join(tmpdir(),'msa-periodes-'));
  const env = {...process.env,MSA_PORT:'18098',MSA_STORAGE_DIR:directory,MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const url = 'http://127.0.0.1:18098/';
  const report = name => page.goto(url + '?p=1&page=documents&report=' + name);
  const button = name => page.getByRole('button',{name,exact:true});
  const link = name => page.getByRole('link',{name,exact:true});
  const field = name => page.getByLabel(name,{exact:true});
  const dialog = page.locator('.budget-sheet[open]');
  const rows = page.locator('.budget tbody td');
  const errors = [];
  page.on('pageerror',error => errors.push(error.message));
  async function layout(name) {
    await page.waitForLoadState('load');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({path:test.info().outputPath(name+'.png'),fullPage:true});
  }
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:360,height:760});
    await page.goto(url);
    const email = 'test@example.invalid';
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill(email);
    await page.getByLabel('Mot de passe').fill('Test!Compta1');
    await button('Créer mon compte administrateur').click();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    const data = {name:'Gestion',admin:{name:'Admin',username:'admin',email},fee:150,
      participants:[{name:'Test',email:'test2@example.invalid',received:30}],budget:{Frais:500},
      expenses:[{budget:'Frais',label:'Sans date',amount:50}]};
    execFileSync('php',['bin/import-project.php'],{env,cwd,input:JSON.stringify(data)});
    execFileSync('php',['-r',[
      'require "bootstrap.php"; require "app/Accounts.php"; require "app/Projects.php"; require "app/Rates.php";',
      '$s = (new Accounts($storage))->projects(1);',
      '$s->saveProvider(1,0,"Fournisseur","100",1,"Chalet");',
      '$s->record(1,"spend",1,"10","2024-06-30","CHF","Avant",bin2hex(random_bytes(16)));',
      '$s->record(1,"spend",1,"40","2024-07-01","CHF","Acompte",bin2hex(random_bytes(16)),1,match:"1");',
      '$s->record(1,"spend",1,"20","2025-06-30","CHF","Repas",bin2hex(random_bytes(16)));',
      '$s->record(1,"spend",1,"80","2025-07-01","CHF","Après",bin2hex(random_bytes(16)));',
      '$e = $s->createProject("Voyage", base:"EUR");',
      '$s->addBudgetItem($e,"Caisse","12400","asset","cash");',
      '$s->addBudgetItem($e,"Emprunt","850","liability");',
      '$s->addBudgetItem($e,"Participations des élèves","34000","income");',
      '$s->addBudgetItem($e,"Bus","1700");',
      '$s->addBudgetItem($e,"Frais divers","125","expense",typeNumber:7);',
      '$s->addBudgetItem($e,"Mémo","100","offbook");'
    ].join(' ')],{cwd,env});
    const checkBudgetTitle = async title => {
      await expect(page.locator('#report-title')).toHaveAccessibleName('Budget');
      await page.emulateMedia({media:'print'});
      await expect(page.locator('#report-title')).toHaveAccessibleName(title);
      await expect(page.locator('.version-line')).toBeHidden();
      await expect(page.locator('small.budget-screen')).toBeHidden();
      await page.emulateMedia({media:'screen'});
    };
    await page.setViewportSize({width:794,height:1123});
    await page.goto(url+'?p=2&page=documents&report=budget');
    await checkBudgetTitle('Budget initial (EUR) · Depuis le début du projet');
    await page.emulateMedia({media:'print'});
    await page.pdf({format:'A4',path:test.info().outputPath('budget-impression.pdf')});
    await expect(page.locator('.budget')).toHaveCount(6);
    const checkAlignment = async () => {
      const positions = await page.locator('.budget tr, .budget-summary > div').evaluateAll(rows => rows.map(row => {
        const cells = [...row.children];
        return cells.map((cell,i) => {
          const text = document.createRange();
          text.selectNodeContents(cell);
          return i ? text.getBoundingClientRect().right : text.getBoundingClientRect().left;
        });
      }));
      const columns = positions.find(row => row.length === 5);
      for (const row of positions) {
        const indices = {2:[0,3],4:[0,1,3,4],5:[0,1,2,3,4]}[row.length];
        row.forEach((position,i) => expect(Math.abs(position - columns[indices[i]])).toBeLessThan(1));
      }
    };
    await checkAlignment();
    await page.emulateMedia({media:'screen'});
    for (const width of [320,360,440,441,561,641,1280]) {
      await page.setViewportSize({width,height:900});
      if ([320,360,1280].includes(width)) await layout('alignement-budget-'+width);
      await checkAlignment();
      expect(await page.locator('.budget tr > :not(:first-child)').evaluateAll(cells =>
        cells.filter(c => c.scrollWidth > c.clientWidth + 1).map(c => c.textContent.trim())), 'Débordement à '+width+' px').toEqual([]);
    }
    await page.setViewportSize({width:360,height:760});
    await page.goto(url+'?p=1&page=settings');
    await field('Début de l’exercice').fill('01.07.2024');
    await field('Fin de l’exercice').fill('30.06.2025');
    await button('Enregistrer la configuration').click();
    await expect(field('Fin de l’exercice')).toHaveValue('30.06.2025');
    await report('budget');
    await expect(rows).toHaveText(["200","0","500","300"]);
    await checkBudgetTitle('Budget initial (CHF) · Depuis le début du projet');
    await button('Modifier le budget').click();
    await button('+ Budget').click();
    await dialog.getByLabel('Nom du budget').fill('Prévisions');
    await expect(dialog.getByLabel('Date de début')).toHaveValue('01.07.2024');
    await layout('nouveau-budget');
    await dialog.getByLabel('Date de fin').fill('30.06.2024');
    await button('Créer le budget').click();
    await expect(dialog.getByRole('alert')).toContainText('précède');
    await dialog.getByLabel('Date de fin').fill('30.06.2025');
    await button('Créer le budget').click();
    await expect(rows).toHaveText(["60","0","500","440"]);
    await checkBudgetTitle('Prévisions (CHF) · 01.07.2024 – 30.06.2025');
    await expect(page.locator('.undated')).toContainText('sans date');
    await layout('budget-version');
    await link('Budget de Frais').click();
    await field('Montant du budget').fill('599.50');
    await button('Enregistrer le poste').click();
    await expect(rows).toHaveText(["60","0","600","540"]);
    await expect(page.locator('.budget tfoot td')).toHaveText(["60","0","600","540"]);
    await link('Aperçu').click();
    await expect(page.locator('.metrics a').last()).toContainText('Prévisions');
    await expect(page.locator('.metrics a').last().locator('strong')).toHaveText("540.-");
    await expect(page.locator('.cash h2')).toHaveText("−170.-");
    await report('budget');
    await field('Budget affiché').selectOption({label:'Budget initial'});
    await expect(rows).toHaveText(["200","0","500","300"]);
    await field('Budget affiché').selectOption({label:'Prévisions'});
    await expect(rows).toHaveText(["60","0","600","540"]);
    await button('Modifier le budget').click();
    await link('Budget de Frais').click();
    await expect(field('Montant du budget')).toHaveValue('599.50');
    await button('Enregistrer le poste').click();
    await button('Modifier le budget').click();
    await button('Modifier la version').click();
    await dialog.getByLabel('Nom du budget').fill('Un jour');
    await dialog.getByLabel('Date de fin').fill('01.07.2024');
    await button('Enregistrer la version').click();
    await expect(rows).toHaveText(["40","0","600","560"]);
    await button('Modifier la version').click();
    await dialog.locator('summary').click();
    await button('Confirmer la suppression').click();
    await expect(rows).toHaveText(["200","0","500","300"]);
    await expect(page.locator('.version-picker option')).toHaveCount(1);
    await link('‹ Documents').click();
    await link('Balances de vérifications').click();
    await expect(page).toHaveURL(/report=trial/);
    await expect(page.locator('#report-title')).toHaveText('Balances de vérifications');
    await button('Modifier les balances').click();
    await expect(page.locator('#layout-title')).toHaveText('Composition · Balances de vérifications');
    await button('Fermer').click();
    await page.emulateMedia({media:'print'});
    await expect(page.getByRole('heading',{name:'Balances de vérifications',exact:true})).toBeVisible();
    await page.emulateMedia({media:'screen'});
    await expect(page.locator('.trial tr').filter({hasText:'Liquidités'}).locator('td')).toHaveText(["−10","0","60","−70"]);
    await expect(page.locator('.trial tr').filter({hasText:'Créances ouvertes'}).locator('td')).toHaveText(["150","0","0","150"]);
    await expect(page.getByText(/1 participation initiale sans date incluse/)).toBeVisible();
    expect(await page.locator('.trial').evaluate(t => t.offsetWidth <= t.parentElement.clientWidth)).toBe(true);
    await layout('balance-periode');
    await report('balance');
    await expect(field('Bilan au')).toHaveValue('30.06.2025');
    await expect(page.getByText('Résultat de l’exercice',{exact:true})).toBeVisible();
    await expect(page.locator('.report-total dd')).toHaveText(["150","150"]);
    await report('result');
    await expect(page.locator('.report-total dd').last()).toHaveText("−20");
    await field('Du').fill('30.06.2025');
    await field('Au').fill('01.07.2025');
    await button('Afficher').click();
    await expect(page.locator('.report-total dd').last()).toHaveText("−100");
    await report('journal');
    await expect(page.locator('.entries')).toContainText('Acompte');
    await expect(page.locator('.entries')).toContainText('Repas');
    await expect(page.locator('.entries')).not.toContainText('Avant');
    await expect(page.locator('.entries')).not.toContainText('Après');
    await page.locator('.undated a').click();
    await expect(page.locator('.entries')).toContainText('Sans date');
    const consultation = page.url();
    await expect(page.locator('#date-entries, .date-entry')).toHaveCount(0);
    await button('Modifier le journal').click();
    await expect(page.locator('.entries')).toContainText('Sans date');
    const selection = page.locator('.date-entry input');
    await expect(selection).toHaveCount(3);
    await expect(button('Appliquer (0)')).toBeDisabled();
    await field('Tout sélectionner').check();
    await expect(button('Appliquer (3)')).toBeEnabled();
    await button('Participations initiales (1)').click();
    await expect(page.locator('.date-entry input:checked')).toHaveCount(1);
    await expect(page.locator('.date-entry input[data-initial]')).toBeChecked();
    await page.locator('.date-entry').filter({hasText:'Encaissement'}).click();
    await field('Date commune').fill('01.07.2024');
    const posted = await page.locator('#date-entries').evaluate(form => Object.fromEntries(new FormData(form)));
    expect((await page.request.post(consultation,{form:posted})).status()).toBe(403);
    for (const width of [320,360,832,1088,1104,1280]) {
      await page.setViewportSize({width,height:820});
      expect(await selection.evaluateAll(boxes => boxes.every(box => {
        const cell = box.closest('th');
        const pen = cell.querySelector('.pencil svg').getBoundingClientRect();
        const square = box.getBoundingClientRect();
        const title = box.closest('label').getBoundingClientRect();
        const details = cell.querySelector('small').getBoundingClientRect();
        return Math.abs(pen.top + pen.height / 2 - square.top - square.height / 2) < 1
          && pen.left >= 0 && pen.right < square.left && square.left - pen.right < 16
          && square.right <= cell.getBoundingClientRect().left && Math.abs(title.left - details.left) < 1;
      }))).toBe(true);
      await layout('date-groupee-'+width);
    }
    await page.setViewportSize({width:360,height:760});
    await button('Appliquer (2)').click();
    await expect(page.getByRole('status')).toHaveText('2 écritures datées du 01.07.2024.');
    await expect(page).toHaveURL(/edit=1/);
    await expect(selection).toHaveCount(1);
    await expect(page.locator('.date-entry')).toHaveText('Dépense');
    await link('Revenir à la période ›').click();
    await expect(page.locator('.entries tr').filter({hasText:'01.07.2024'})).toHaveCount(3);
    await expect(page.locator('#date-entries, .date-entry')).toHaveCount(0);
    await report('statement&account=d1');
    await button('Modifier l’extrait de compte').click();
    await page.locator('.statement a').filter({hasText:'Facture'}).click();
    await expect(page.locator('#document-form')).toBeVisible();
    await link('‹ Extrait de compte').click();
    await expect(button('Modifier l’extrait de compte')).toHaveAttribute('aria-pressed','true');
    await button('Modifier l’extrait de compte').click();
    await page.locator('.statement a').filter({hasText:'Facture'}).click();
    await expect(page.locator('#paper-title')).toContainText('Facture n°');
    await link('Modifier').click();
    await field('Montant facturé').fill('180');
    await button('Enregistrer la facture').click();
    await expect(page).toHaveURL(/report=statement&account=d1/);
    await expect(page.locator('.statement tfoot td')).toHaveText("150");
    await page.locator('.statement a').filter({hasText:'Encaissement'}).click();
    await expect(page.locator('#paper-title')).toContainText('Encaissement n°');
    await layout('detail-encaissement');
    await link('Modifier').click();
    await field('Montant').fill('40');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(page).toHaveURL(/report=statement&account=d1/);
    await expect(page.locator('.statement tfoot td')).toHaveText("140");
    await report('statement&account=c1');
    await page.locator('.statement a').filter({hasText:'Facture'}).click();
    await expect(page.locator('#paper-title')).toContainText('Facture reçue');
    await link('‹ Extrait de compte').click();
    await page.locator('.statement a').filter({hasText:'Versement'}).click();
    await expect(page.locator('#paper-title')).toContainText('Versement n°');
    await link('Modifier').click();
    await field('Montant').fill('35');
    await button('Enregistrer la modification').click();
    await page.getByLabel('Oui, garder le solde').check();
    await button('Enregistrer la modification').click();
    await expect(page.locator('.statement tfoot td')).toHaveText("65");
    execFileSync('php',['-r',[
      'require "bootstrap.php"; require "app/Accounts.php"; require "app/Projects.php"; require "app/Rates.php";',
      '$s=(new Accounts($storage))->projects(1);',
      '$s->saveProvider(1,0,"Auberge","550",1,"Séjour","2024-12-31");',
      '$s->saveProvider(1,0,"Bar",null,1);'
    ].join(' ')],{env,cwd});
    await actorsTab(page, 'Prestataires');
    await expect(page.locator('th[aria-sort="descending"]')).toHaveText('Échu');
    await expect(page.locator('.creditors tbody tr').first()).toContainText('AUBERGE');
    await expect(page.locator('.creditors tbody tr').filter({hasText:'BAR'})).toHaveCount(0);
    await page.getByRole('searchbox').fill('bar');
    await button('Rechercher').click();
    await expect(page.locator('.creditors tbody th')).toHaveText('BAR');
    await link('Effacer').click();
    await page.getByRole('button',{name:/Fiches sans montant dû/}).click();
    for (const [column,first] of [['Versé','FOURNISSEUR'],['Facturé','AUBERGE'],['Dû','AUBERGE'],['Échu','AUBERGE']]) {
      await button(column).click();
      await expect(page.locator('.creditors tbody tr').first()).toContainText(first);
      await button(column).click();
      await expect(page.locator('th[aria-sort]')).toHaveAttribute('aria-sort','ascending');
      if (column !== 'Versé') await expect(page.locator('.creditors tbody tr').last()).toContainText('BAR');
    }
    await button('Prestataire').click();
    await expect(page.locator('.creditors tbody th')).toHaveText(['AUBERGE','BAR','FOURNISSEUR']);
    await layout('tri-prestataires');
    const sale = execFileSync('php',['-r',[
      'require "bootstrap.php"; require "app/Accounts.php"; require "app/Projects.php"; require "app/Rates.php";',
      '$s=(new Accounts($storage))->projects(1);',
      '$s->addBudgetItem(1,"Ventes","300","income");',
      'echo array_column($s->read(1)["items"],"id","name")["Ventes"];'
    ].join(' ')],{env,cwd,encoding:'utf8'});
    for (const [origin,back] of [['&target=1','debitors'],['','overview'],['&income_item='+sale,'documents&report=budget'],['&income_item='+sale+'&from=ops','ops']]) {
      await page.goto(url + '?p=1&page=receive' + origin);
      await link('Encaisser sans participant ›').click();
      await expect(page.locator('.back')).toHaveAttribute('href',new RegExp('page=' + back));
      await link('Encaisser pour un participant ›').click();
      await expect(page.locator('.back')).toHaveAttribute('href',new RegExp('page=' + back));
    }
    const centeredCalendars = async () => {
      const calendars = page.locator('.date-field:visible');
      await expect(calendars.first()).toBeVisible();
      expect(await calendars.evaluateAll(fields => fields.every(el => {
        const input = el.querySelector('input').getBoundingClientRect();
        const button = el.querySelector('button').getBoundingClientRect();
        const icon = el.querySelector('button svg').getBoundingClientRect();
        return button.top > input.top && button.bottom < input.bottom && button.right < input.right
          && Math.abs(input.top + input.height / 2 - icon.top - icon.height / 2) < 1;
      }))).toBe(true);
    };
    await report('journal');
    await centeredCalendars();
    await report('budget');
    const editFrais = async () => {
      await button('Modifier le budget').click();
      await link('Budget de Frais').click();
      await expect(field('Date de saisie')).toHaveAttribute('placeholder','jj.mm.aaaa');
    };
    await page.setViewportSize({width:360,height:820});
    await editFrais();
    await centeredCalendars();
    await field('Montant du budget').fill('310');
    await field('Date de saisie').fill('15.12.2024');
    await field('Date de début').fill('01.01.2025');
    await field('Date de fin').fill('31.01.2025');
    await layout('budget-montant');
    await button('Enregistrer le poste').click();
    await editFrais();
    await expect(field('Date de saisie')).toHaveValue('15.12.2024');
    await link('+ Ajouter un montant').click();
    await expect(field('Date de début')).toHaveAttribute('placeholder','jj.mm.aaaa');
    await field('Montant du budget').fill('50');
    await field('Date de saisie').fill('18.12.2024');
    await field('Date de début').fill('11.01.2025');
    await field('Date de fin').fill('20.01.2025');
    await button('Enregistrer le poste').click();
    await expect(page.getByRole('alert')).toContainText('recouvre');
    await expect(page.locator('.forecast-overlap input:checked')).toHaveCount(0);
    await expect(page.locator('.forecast-overlap')).toContainText('210.- conservés');
    await layout('budget-chevauchement');
    await page.getByText('Remplacer',{exact:true}).click();
    await button('Enregistrer le poste').click();
    const total = page.locator('.budget tbody tr').filter({hasText:'Frais'}).locator('td').nth(2);
    await expect(total).toHaveText("260");
    await editFrais();
    await expect(page.locator('.forecast-list a strong')).toHaveText(["100.-","50.-","110.-"]);
    await field('Montant du budget').fill('20');
    await field('Date de début').fill('31.01.2025');
    await field('Date de fin').fill('01.02.2025');
    await button('Enregistrer le poste').click();
    await page.getByText('Additionner',{exact:true}).click();
    await button('Enregistrer le poste').click();
    await expect(total).toHaveText("280");
    await page.goto(url+'?p=1&page=ops&kind=budget&item=1&edit=1');
    await expect(page.locator('.doc-line')).toHaveCount(4);
    await expect(page.locator('.doc-line time').filter({hasText:'15.12.2024'})).toHaveCount(2);
    await page.locator('.doc-line').filter({hasText:'18.12.2024'}).click();
    await expect(field('Date de début')).toHaveValue('11.01.2025');
    await field('Date de saisie').fill('19.12.2024');
    await button('Enregistrer le poste').click();
    await expect(page.locator('.doc-line time').filter({hasText:'19.12.2024'})).toHaveCount(1);
    expect(errors).toEqual([]);
  } finally {
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('transfert privé du projet et logo GSA', async ({page}) => {
  test.setTimeout(60000);
  page.setDefaultTimeout(8000);
  const directory = mkdtempSync(join(tmpdir(),'msa-transfert-'));
  const cwd = join(__dirname,'..');
  const env = {...process.env, MSA_PORT:'18100', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const url = 'http://127.0.0.1:18100/';
  const button = name => page.getByRole('button',{name,exact:true});
  const archive = join(directory,'copie.msa');
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:360,height:760});
    await page.goto(url);
    const brand = page.locator('.brand img');
    await expect(brand).toHaveAccessibleName('GSA · Gérer ses activités');
    for (const [width,height,colorScheme,variant] of [
      [1280,850,'light','complet'], [390,844,'dark','complet-fond-fonce'],
      [360,720,'dark','compact-fond-fonce'], [320,640,'light','compact'],
    ]) {
      await page.setViewportSize({width,height});
      await page.emulateMedia({colorScheme});
      await expect.poll(() => brand.evaluate(el=>el.currentSrc && new URL(el.currentSrc).searchParams.get('asset'))).toBe('gsa-'+variant);
      await brand.evaluate(el=>el.decode());
      const box = await brand.boundingBox();
      expect(box.width / box.height).toBeCloseTo(949 / (height <= 740 ? 490 : 634), 2);
      expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBe(width);
      await page.screenshot({path:test.info().outputPath('logo-'+variant+'.png'), fullPage:true});
    }
    await page.setViewportSize({width:360,height:760});
    const icon = await page.request.get(new URL(await page.locator('[rel=icon]').getAttribute('href'), url).href);
    expect(await icon.body()).toEqual(readFileSync(join(cwd,'app','brand.svg')));
    const manifest = await (await page.request.get(new URL(await page.locator('[rel=manifest]').getAttribute('href'), url).href)).json();
    expect(manifest.short_name).toBe('GSA');
    expect(manifest.icons.some(icon=>icon.purpose==='maskable')).toBe(true);
    const apple = await page.locator('[rel=apple-touch-icon]').getAttribute('href');
    for (const {src, sizes} of [...manifest.icons, {src:apple, sizes:'180x180'}]) {
      const response = await page.request.get(new URL(src, url).href);
      const png = await response.body();
      expect(response.headers()['content-type']).toBe('image/png');
      expect(png.readUInt32BE(16)+'x'+png.readUInt32BE(20)).toBe(sizes);
      expect(Buffer.compare(png,readFileSync(join(cwd,'app','icon-'+sizes.split('x')[0]+'.png')))).toBe(0);
    }
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('proprietaire@example.invalid');
    await page.getByLabel('Mot de passe').fill('Essai!42');
    await button('Créer mon compte administrateur').click();
    await page.getByRole('link',{name:'+ Ajouter'}).click();
    await page.getByLabel('Nom du projet').fill('Tour 2027');
    await button('Créer le projet').click();
    await page.goto(url+'?p=1&page=settings');
    const pending = page.waitForEvent('download');
    await button('Exporter le projet').click();
    const download = await pending;
    expect(download.suggestedFilename()).toMatch(/^Tour-2027-.*\.msa$/);
    await download.saveAs(archive);
    expect(readFileSync(archive,'utf8')).not.toContain('proprietaire@example.invalid');
    await page.goto(url+'?page=projects');
    await page.getByText('Exporter un projet',{exact:true}).click();
    await expect(page.getByLabel('Projet à exporter')).toHaveValue('1');
    await page.getByText('Importer un projet',{exact:true}).click();
    await page.getByLabel('Fichier du projet').setInputFiles(archive);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.screenshot({path:test.info().outputPath('transfert.png'),fullPage:true});
    await button('Importer le projet').click();
    await expect(page.getByRole('alert')).toContainText('porte déjà ce nom');
    await page.getByLabel('Fichier du projet').setInputFiles(archive);
    await page.getByLabel('Nouveau nom').fill('Copie du tour');
    await button('Importer le projet').click();
    await expect(page).toHaveURL(url+'?p=2&page=overview');
    await expect(page.getByRole('status')).toContainText('Projet importé');
    await page.goto(url+'?page=projects');
    await expect(page.locator('.project-list li')).toHaveCount(2);
    await expect(page.getByRole('link',{name:'Copie du tour'})).toBeVisible();
  } finally {
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('partage uniquement, invitation et décompte privé', async ({page, browser}) => {
  test.setTimeout(130000);
  const directory = mkdtempSync(join(tmpdir(), 'msa-partage-'));
  const cwd = join(__dirname, '..');
  const env = {...process.env, MSA_PORT:'18101', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const url = 'http://127.0.0.1:18101/';
  const guest = await browser.newPage({viewport:{width:360,height:790}});
  for (const client of [page,guest]) client.setDefaultTimeout(12000);
  const button = (client,name) => client.getByRole('button',{name,exact:true});
  const email = 'julie@example.invalid';
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('noe@example.invalid');
    await page.getByLabel('Mot de passe').fill('Essai!42');
    await button(page,'Créer mon compte administrateur').click();
    await page.getByRole('link',{name:'+ Ajouter'}).click();
    await page.getByLabel('Nom du projet').fill('Week-end à Lausanne');
    await button(page,'Créer le projet').click();
    await page.getByRole('link',{name:'Partage',exact:true}).click();
    const participation = page.getByRole('switch',{name:'Me compter dans les nouvelles dépenses'});
    await expect(participation).toBeChecked();
    await participation.click();
    await expect(participation).not.toBeChecked();
    await expect(page.locator('.group-subtitle')).toContainText('0 personne');
    await expect(page.locator('.group-add')).toHaveCount(0);
    await expect(page.locator('.group-totals strong')).toHaveCount(1);
    await page.locator('.group-invite summary').click();
    await page.getByLabel('Adresse courriel').fill(email);
    await button(page,'Inviter au partage').click();
    await expect(page.getByRole('status')).toContainText('test');
    const pin = readFileSync(join(directory,'mail-test/2.txt'),'utf8').match(/code GSA est (\d{4})/)[1];
    await guest.goto(url+'?page=code');
    await guest.getByLabel('Adresse courriel ou identifiant').fill(email);
    await guest.getByLabel('Code à 4 chiffres').fill(pin);
    await button(guest,'Valider le code').click();
    await expect(guest).toHaveURL(/page=sharing/);
    await expect(guest.getByRole('switch')).toHaveCount(0);
    await expect(guest.locator('.group-subtitle')).toContainText('1 personne');
    await expect(guest.locator('.choices input:checked')).toHaveCount(1);
    await expect(guest.locator('.group-panels')).not.toContainText('noe');
    await page.reload();
    await expect(participation).not.toBeChecked();
    await page.locator('.group-add summary').click();
    await expect(page.getByLabel('Payé par')).toBeVisible();
    await expect(page.locator('#expense-form')).not.toContainText(/Libellé|Cette dépense reste/);
    expect(await page.locator('#expense-form').evaluate(f=>Math.abs(f.clientWidth-f.parentElement.clientWidth)<2)).toBe(true);
    await page.locator('.group-add').screenshot({path:test.info().outputPath('ajout-desktop.png')});
    await expect(page.locator('[name=payer] option:not([value=""])')).toHaveText(['julie']);
    await expect(page.locator('.choices input:checked')).toHaveCount(1);
    await participation.click();
    await expect(participation).toBeChecked();
    await guest.reload();
    await expect(guest.locator('nav,.group-invite,[name=payer],.cash h2')).toHaveCount(0);
    for (const [client,width] of [[page,1280],[guest,320],[guest,360]]) {
      await client.setViewportSize({width, height:790});
      await expect(client.locator('.group .back')).toHaveCount(0);
      await expect(client.locator('.group-subtitle')).toHaveText('2 personnes · Base CHF', {useInnerText:true});
      const summary = client.locator('.group-summary');
      await expect(summary.getByRole('button',{name:'Imprimer'})).toBeVisible();
      expect(await summary.evaluate(row => {
        const p = row.querySelector('p');
        const text = p.getBoundingClientRect();
        const print = row.querySelector('[data-print]').getBoundingClientRect();
        return text.height <= parseFloat(getComputedStyle(p).lineHeight) + 1
          && text.right < print.left && Math.abs(print.right - row.getBoundingClientRect().right) < 1
          && Math.abs(text.top + text.height / 2 - print.top - print.height / 2) < 1;
      }), 'En-tête du partage à ' + width + ' px').toBe(true);
      await client.screenshot({path:test.info().outputPath('entete-partage-' + width + '.png')});
    }
    await expect(guest.locator('body')).not.toContainText(/noe@example|comptabilité|Prestataires|Documents/);
    for (const route of ['ops','settings','documents&report=journal','spend','debitors','advances','settlement','invoice&attachment=1']) {
      expect((await guest.request.get(url+'?p=1&page='+route)).status(),route).toBe(403);
    }
    const csrf = await guest.locator('[name=csrf]').first().inputValue();
    for (const form of [{action:'spend'}, {action:'shared-expense',payer:1}, {action:'shared-refund'}, {action:'share-invite'},
      {action:'share-participation',participate:'0'}]) {
      expect((await guest.request.post(guest.url(),{form:{...form,csrf}})).status()).toBe(403);
    }
    await guest.locator('.group-add summary').click();
    const sharedForm = guest.locator('#expense-form');
    const sharedAmount = sharedForm.locator('[name=amount]');
    await expect(sharedForm).not.toContainText(/Libellé|Payé par|Cette dépense reste/);
    await expect(sharedForm.locator('[name=payer]')).toHaveCount(0);
    await expect(guest.locator('.choices input:checked')).toHaveCount(2);
    await guest.getByLabel('Libellé').fill('Hébergement');
    await sharedAmount.fill("6'540.01");
    await guest.screenshot({path:test.info().outputPath('partage-saisie.png'),fullPage:true});
    await button(guest,'Enregistrer la dépense').click();
    await expect(guest.getByRole('status')).toHaveText('Dépense partagée.');
    await expect(guest.locator('.group-totals strong')).toHaveText(["6'540.-","3'270.-","3'270.01"]);
    await expect(guest.locator('.group-payment')).toContainText('noe → julie');
    await expect(guest.locator('.group-payment details')).toHaveCount(0);
    await expect(guest.locator('.group-expenses summary strong')).toHaveText("6'540.-");
    await guest.locator('.group-expenses > details > summary').click();
    await expect(guest.locator('.group-expenses details > small')).toHaveText("Montant exact · 6'540.01");
    await expect(guest.locator('.group-expenses details > div strong')).toHaveText(["3'270.01","3'270.-"]);
    expect(await guest.evaluate(()=>document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    for (const width of [320,360,1280]) {
      await guest.setViewportSize({width,height:790});
      await expect(guest.locator('.expense-line')).toBeVisible();
      const expensePanel = guest.locator('.group-expenses').first();
      await expensePanel.screenshot({path:test.info().outputPath('depense-'+width+'.png')});
      expect(await expensePanel.evaluate(panel => {
        const aligned = selector => {
          const boxes = [...panel.querySelectorAll(selector)].map(node => node.getBoundingClientRect());
          return boxes.every((r,i) => r.width > 0 && (!i || r.left > boxes[i-1].right)
            && Math.abs(r.top + r.height/2 - boxes[0].top - boxes[0].height/2) < 2);
        };
        return panel.scrollWidth <= panel.clientWidth && aligned('.expense-line > *')
          && aligned('.expense-actions .doc-edit, .expense-actions summary');
      }), 'Dépense et actions sur deux lignes distinctes à '+width+' px').toBe(true);
    }
    await guest.setViewportSize({width:360,height:790});
    await guest.screenshot({path:test.info().outputPath('partage-mobile.png'),fullPage:true});
    await guest.getByRole('link',{name:'Modifier ma dépense'}).click();
    await expect(sharedAmount).toHaveValue('6540.01');
    await expect(sharedForm).not.toContainText(/Libellé|Payé par/);
    await expect(sharedForm.locator('[name=payer]')).toHaveCount(0);
    expect(await sharedForm.evaluate(f=>Math.abs(f.clientWidth-f.parentElement.clientWidth)<2)).toBe(true);
    await guest.locator('.group-add').screenshot({path:test.info().outputPath('modification-mobile.png')});
    await guest.getByLabel('Libellé').fill('Hébergement en ville');
    await button(guest,'Enregistrer les modifications').click();
    const expenses = guest.locator('.group-expenses > details > summary.row');
    await expect(expenses).toContainText('Hébergement en ville');
    await expect(expenses).toHaveCount(1);
    await guest.locator('.group-add > summary').click();
    await guest.getByLabel('Libellé').fill('Saisie en double');
    await sharedAmount.fill('23');
    await button(guest,'Enregistrer la dépense').click();
    await expenses.filter({hasText:'Saisie en double'}).click();
    await guest.locator('.group-expenses > details[open] .cancel-expense > summary').click();
    await button(guest,'Confirmer l’annulation').click();
    await expect(guest.getByRole('status')).toContainText('Dépense annulée');
    await expect(expenses).toHaveCount(1);
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
      $p=(new Accounts($storage))->projects(1);
      for ($i=1;$i<=17;++$i) $p->saveParticipant(1,0,'Personne '.$i,'p'.$i.'@example.invalid');
      $p->addBudgetItem(1,'Divers','100');
      for ($i=1;$i<=3;++$i) $p->saveProvider(1,0,'Service '.$i,'',1);
      $db=new PDO("sqlite:$storage/msa.sqlite");
      $db->exec("INSERT INTO fx_daily VALUES ('2025-05-01','2025-05-01',90000000,80000000)");
      $db->prepare("INSERT INTO fx_attempts VALUES ('2025-05-02',?),('2024-01-01',?),('manual:2024-01-01',?)")
        ->execute([time()+900,time()+900,time()+900]);`],{cwd,env});
    await guest.locator('.group-add > summary').click();
    await sharedForm.getByLabel('Libellé').fill('Trajet');
    await sharedForm.getByLabel('Devise').selectOption('EUR');
    await sharedAmount.fill('10');
    const day = sharedForm.locator('[name=date]');
    await expect(day).toHaveAttribute('placeholder','jj.mm.aaaa');
    await day.fill('01.01.2024');
    await day.press('Tab');
    await button(guest,'Enregistrer la dépense').click();
    await expect(guest.locator('#rate-message')).toContainText('Cours OFDF indisponible');
    await button(guest,'Mettre à jour le cours OFDF').click();
    await expect(guest.locator('#rate-message')).toContainText('déjà');
    await day.fill('02.05.2025');
    await day.press('Tab');
    await button(guest,'Enregistrer la dépense').click();
    await expect(guest.getByRole('status')).toContainText('Cours OFDF du 01.05.2025 utilisé');
    const trip = expenses.filter({hasText:'Trajet'});
    await trip.click();
    const tripDetail = guest.locator('.group-expenses > details[open]');
    await expect(tripDetail).toContainText('10 EUR = 9 CHF');
    await tripDetail.getByRole('link',{name:'Modifier ma dépense'}).click();
    await expect(sharedForm.getByLabel('Devise')).toHaveValue('EUR');
    await expect(sharedAmount).toHaveValue('10');
    await button(guest,'Enregistrer les modifications').click();
    await trip.click();
    await tripDetail.locator('.cancel-expense > summary').click();
    await button(guest,'Confirmer l’annulation').click();
    await expect(expenses).toHaveCount(1);
    await expect(guest.locator('.group-totals strong').last()).toHaveText("3'270.01");
    await guest.goto(url+'?page=projects');
    const counts = guest.locator('.project-list small');
    const rightSpace = () => counts.evaluate(el =>
      el.closest('li').getBoundingClientRect().right - el.getBoundingClientRect().right);
    await expect(counts).toHaveText('Partage des frais');
    await expect(counts.locator('.app-icon')).toHaveCount(0);
    expect(await rightSpace()).toBeGreaterThanOrEqual(12);
    await guest.screenshot({path:test.info().outputPath('activites-partage.png')});
    await guest.locator('.project-list a').click();
    await page.reload();
    await page.screenshot({path:test.info().outputPath('partage-desktop.png'),fullPage:true});
    const glyph = await guest.locator('.project-brand .project-glyph').textContent();
    await headerLink(guest,'Mon profil');
    const returnToTrip = guest.getByRole('link',{name:'Week-end à Lausanne',exact:true});
    await expect(returnToTrip.locator('.project-glyph')).toHaveText(glyph);
    await expect(guest.locator('.back, .profile-link, .menu-button')).toHaveCount(0);
    await expect(guest.getByText('Nom de la personne',{exact:true})).toHaveCount(0);
    const displayName = guest.getByRole('textbox',{name:'Prénom et nom',exact:true});
    await expect(displayName).toHaveAccessibleDescription('Apparaît dans vos partages de frais.');
    await displayName.fill('Julie Lévy');
    await button(guest,'Enregistrer mon profil').click();
    await expect(guest.getByRole('status')).toHaveText('Profil enregistré.');
    await expect(displayName).toHaveValue('Julie Lévy');
    await expect(guest.getByLabel('Pseudonyme')).toHaveValue('');
    await guest.screenshot({path:test.info().outputPath('nom-profil.png'),fullPage:true});
    await returnToTrip.click();
    await expect(guest).toHaveURL(url+'?p=1&page=sharing');
    await expect(guest.locator('.group-payment')).toContainText('noe → Julie Lévy');
    await page.setViewportSize({width:320,height:760});
    await participation.click();
    await expect(participation).not.toBeChecked();
    await expect(page.locator('.group-payment')).toContainText('noe → Julie Lévy');
    await expect(page.locator('.group-totals strong').last()).toHaveText("3'270.01");
    await expect(page.locator('.group-subtitle')).toContainText('1 personne');
    await expect(page.locator('.choices label')).toHaveText(['Julie Lévy']);
    await page.screenshot({path:test.info().outputPath('participation-mobile.png'),fullPage:true});
    expect(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await participation.click();
    await expect(participation).toBeChecked();
    await page.setViewportSize({width:1280,height:800});
    await expect(page.locator('.group-expenses .doc-edit')).toHaveCount(0);
    await page.locator('.group-invite > summary').click();
    await page.getByLabel('Nom de la personne').fill('Paul');
    await button(page,'Ajouter par nom').click();
    await expect(page.locator('.group-subtitle')).toContainText('3 personnes');
    await page.locator('.group-invite > summary').click();
    const named = page.locator('.share-roster form').filter({hasText:'Paul'});
    await named.locator('summary').click();
    await named.getByRole('button',{name:'Retirer du partage'}).click();
    await expect(page.locator('.group-subtitle')).toContainText('2 personnes');
    await page.locator('.group-invite > summary').click();
    await named.getByRole('button',{name:'Réintégrer'}).click();
    await expect(page.locator('.group-subtitle')).toContainText('3 personnes');
    await page.locator('.group-payment summary').click();
    await button(page,'Confirmer le remboursement').click();
    await expect(page.getByRole('status')).toHaveText('Remboursement enregistré.');
    await expect(page.locator('.group-expenses').last()).toContainText('noe → Julie Lévy');
    await guest.reload();
    await expect(guest.locator('.group-payment')).toHaveCount(0);
    await expect(guest.locator('.group-totals strong').last()).toHaveText('0.-');
    await expenses.click();
    await expect(guest.locator('.cancel-expense > summary')).toHaveCount(0);
    await expect(guest.locator('.cancel-expense')).toContainText('Annulation impossible');
    await expect(guest.getByRole('link',{name:'Modifier ma dépense'})).toBeVisible();
    await guest.emulateMedia({media:'print'});
    await expect(guest.locator('.group-actions')).toBeHidden();
    await expect(guest.locator('.group-summary [data-print]')).toBeHidden();
    await expect(guest.locator('.group-subtitle')).toHaveText('Week-end à Lausanne · 3 personnes · Base CHF', {useInnerText:true});
    await expect(guest.getByText('Décompte final',{exact:true})).toBeVisible();
    await page.getByRole('link',{name:'Aperçu',exact:true}).click();
    await expect(page.locator('.cash h2')).toHaveText('0.-');
    await expect(page.locator('.movement')).toHaveCount(0);
    await page.goto(url+'?p=1&page=settings');
    await expect(page.locator('.access li').last()).toContainText('Partage uniquement');
    const access = page.locator('.role-choice select').last();
    await access.selectOption('viewer');
    await button(page,'Appliquer').click();
    await expect(access).toHaveValue('viewer');
    await guest.emulateMedia({media:'screen'});
    await guest.reload();
    await expect(guest.locator('.project-nav')).toBeVisible();
    await guest.getByRole('link',{name:'Opérations',exact:true}).click();
    await expect(guest.getByText('Lecture seule')).toBeVisible();
    await expect(guest.locator('.edit-toggle,.new-doc')).toHaveCount(0);
    await guest.getByRole('link',{name:'Partage',exact:true}).click();
    await expect(guest.locator('.group-expenses').first()).toContainText('Hébergement');
    await guest.goto(url+'?page=projects');
    const description = '17 participants · 3 prestataires';
    await expect(guest.locator('.project-list a')).toHaveAccessibleDescription(description);
    for (const width of [320,360,1280]) {
      await guest.setViewportSize({width,height:790});
      expect(await rightSpace()).toBeGreaterThanOrEqual(12);
      if (width < 600) {
        await expect(counts.locator('.count-short')).toHaveText('17 + 3');
        await expect(counts.locator('.count-short > span > .app-icon:visible')).toHaveCount(2);
        await expect(counts.locator('.count-detail')).toBeHidden();
      } else {
        await expect(counts).toHaveText(description,{useInnerText:true});
        await expect(counts.locator('.count-short')).toBeHidden();
      }
      await guest.screenshot({path:test.info().outputPath('activites-'+width+'.png')});
    }
    await page.getByRole('button',{name:'Retirer l’accès de '+email}).click();
    await expect(page.getByRole('status')).toContainText('Accès retiré');
    expect((await guest.request.get(url+'?p=1&page=sharing')).status()).toBe(404);
    expect(readFileSync(join(directory,'server-18101.log'),'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    await guest.close();
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('superadmins et rôles par projet sur ordinateur et mobile', async ({page, browser}) => {
  test.setTimeout(100000);
  const directory = mkdtempSync(join(tmpdir(), 'gsa-roles-'));
  const cwd = join(__dirname,'..');
  const env = {...process.env, MSA_PORT:'18105', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'), {env,encoding:'utf8'});
  const url = 'http://127.0.0.1:18105/';
  const guest = await browser.newPage({viewport:{width:360,height:760},isMobile:true,hasTouch:true});
  const email = 'lea@example.invalid';
  const login = async () => {
    await guest.goto(url+'?page=code');
    await guest.getByLabel('Adresse courriel ou identifiant').fill(email);
    await guest.getByRole('button',{name:'Demander un code local'}).click();
    await expect(guest.getByRole('status')).toBeVisible();
    const pin = readFileSync(join(directory,'mail-test/2.txt'),'utf8').match(/code GSA est (\d{4})/)[1];
    await guest.getByLabel('Code à 4 chiffres').fill(pin);
    await guest.getByRole('button',{name:'Valider le code'}).click();
    await expect(guest).toHaveURL(/page=sharing/);
  };
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('noe@example.invalid');
    await page.getByLabel('Mot de passe').fill('Essai!42');
    await page.getByRole('button',{name:'Créer mon compte administrateur'}).click();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
      $p=(new Accounts($storage))->projects(1);
      $p->createProject('Randonnée'); $p->createProject('Festival');
      $db=new PDO("sqlite:$storage/msa.sqlite");
      $db->exec("INSERT INTO users(email,password_hash) VALUES ('lea@example.invalid',''),('louis@example.invalid','');
          INSERT INTO project_access VALUES(1,2,'sharing'),(1,3,'entry'),(2,3,'viewer')");
    `],{cwd,env});
    await login();
    await expectSiteTools(guest,false);
    await headerLink(guest,'Mes activités');
    await expect(guest).toHaveURL(url+'?page=projects');
    await expectSiteTools(guest,false);
    expect((await guest.request.get(url+'?page=roles')).status()).toBe(403);
    await expectSiteTools(page,true);
    await headerLink(page,'Utilisateurs et rôles');
    await expect(page.locator('.account-roles')).toHaveCount(2);
    await expectSiteTools(page,false);
    await page.screenshot({path:test.info().outputPath('roles.png'),fullPage:true});
    const search = page.getByRole('searchbox');
    await search.fill('lea randonnee');
    await page.getByRole('button',{name:'Rechercher',exact:true}).click();
    await expect(page.locator('.account-roles')).toHaveCount(1);
    await page.getByText('Nommer superadmin',{exact:true}).click();
    await page.getByRole('button',{name:'Confirmer la nomination'}).click();
    await expect(page.getByRole('status')).toContainText('accordé');
    await expect(search).toHaveValue('lea randonnee');
    await guest.reload();
    await expect(guest.getByLabel('Mot de passe')).toBeVisible();
    await login();
    await expectSiteTools(guest,false);
    await headerLink(guest,'Mes activités');
    await expect(guest).toHaveURL(url+'?page=projects');
    await expectSiteTools(guest,true);
    await headerLink(guest,'Mises à jour');
    await expect(guest.getByRole('heading')).toHaveText('Mises à jour');
    await expectSiteTools(guest,false);
    await guest.getByRole('link',{name:'‹ Mes activités'}).tap();
    await expect(guest).toHaveURL(url+'?page=projects');
    await headerLink(guest,'Utilisateurs et rôles');
    await expect(guest.locator('.account-roles')).toHaveCount(2);
    await expect(guest.getByText('Propriétaire',{exact:true})).toHaveCount(2);
    await expect(guest.locator('.role-choice select')).toHaveCount(2);
    await guest.screenshot({path:test.info().outputPath('roles-mobile.png'),fullPage:true});
    expect(await guest.evaluate(()=>document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const festival = guest.locator('.member-role').filter({hasText:'Festival'}).filter({has:guest.locator('select')});
    await festival.locator('select').selectOption('admin');
    await festival.getByRole('button',{name:'Appliquer'}).tap();
    await expect(guest.getByRole('status')).toContainText('enregistré');
    await expect(festival.locator('select')).toHaveValue('admin');
    await expect(guest.locator('.role-choice select').last()).toHaveValue('entry');
    expect((await guest.request.get(url+'?p=2&page=overview')).status()).toBe(404);
    await page.getByText('Retirer le rôle de superadmin',{exact:true}).click();
    await page.getByRole('button',{name:'Confirmer le retrait'}).click();
    await expect(page.getByRole('status')).toContainText('retiré');
    await guest.reload();
    await expect(guest.getByLabel('Mot de passe')).toBeVisible();
    await login();
    expect((await guest.request.get(url+'?page=updates')).status()).toBe(403);
    const csrf = await guest.locator('[name=csrf]').first().inputValue();
    expect((await guest.request.post(url+'?page=roles',{form:{csrf,action:'grant-superadmin',guest:3}})).status()).toBe(403);
    expect(readFileSync(join(directory,'server-18105.log'),'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    await guest.close();
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('navigation tactile, registres, cours OFDF et durée de connexion', async ({browser}) => {
  test.setTimeout(120000);
  const page = await browser.newPage({viewport:{width:360,height:760},hasTouch:true,isMobile:true});
  const directory = mkdtempSync(join(tmpdir(), 'gsa-mobile-'));
  const port = '18104';
  const url = 'http://127.0.0.1:'+port+'/';
  const cwd = join(__dirname,'..');
  const env = {...process.env,MSA_PORT:port,MSA_STORAGE_DIR:directory,MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd,'server',command+'.sh'),{env,encoding:'utf8'});
  const fixture = code => execFileSync('php',['-r',`
    require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
    $p=(new Accounts($storage))->projects(1);
    $db=new PDO("sqlite:$storage/msa.sqlite");
    ${code}
  `],{cwd,env,encoding:'utf8'});
  const button = name => page.getByRole('button',{name,exact:true});
  const link = name => page.getByRole('link',{name,exact:true});
  const errors = [];
  page.on('pageerror', e=>errors.push(e.message));
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto(url);
    const manifest = await (await page.request.get(url+'?asset=manifest')).json();
    expect(manifest.short_name).toBe('GSA');
    for (const icon of manifest.icons) {
      const png = await (await page.request.get(url+icon.src)).body();
      expect(png.readUInt32BE(16)+'x'+png.readUInt32BE(20)).toBe(icon.sizes);
    }
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('mobile@example.invalid');
    await page.getByLabel('Mot de passe').fill('Test!Mobile1');
    await page.getByLabel('Rester connecté pendant 7 jours').check();
    const login = page.waitForResponse(r=>r.request().method()==='POST');
    await button('Créer mon compte administrateur').tap();
    const cookie = (await (await login).headersArray()).find(h=>h.name.toLowerCase()==='set-cookie' && /Max-Age=604(800|799)/.test(h.value));
    expect(cookie?.value).toMatch(/HttpOnly.*SameSite=Lax/i);
    await expect(page.locator('.brand')).toHaveAccessibleName('GSA · Mes activités');
    await expect(page.locator('.brand img')).toHaveAttribute('src', /asset=gsa-logo&v=/);
    await page.locator('.brand img').evaluate(el=>el.decode());
    await page.screenshot({path:test.info().outputPath('logo-mes-projets.png')});
    fixture(`
      $id=$p->createProject('Escapade');
      $key=fn()=>bin2hex(random_bytes(16));
      $p->saveParticipant($id,0,'Lou','lou@example.invalid');
      $p->addBudgetItem($id,'Trajet','550');
      $p->saveProvider($id,0,'Auberge','120',1,'Repas');
      $p->saveClaim($id,1,0,'invoice','100','Billet','','',$key());
      $p->saveClaim($id,1,0,'quote','80','Entrée','','pending',$key());
      $p->saveQuote($id,0,1,1,'140','Séjour','pending',$key(),currency:'EUR',receivedOn:'2025-03-02');
      new Rates($db);
      $db->prepare("INSERT INTO fx_attempts VALUES ('2025-03-02',?)")->execute([time()+900]);
    `);
    await page.goto(url+'?page=projects');
    await expect(page.locator('.count-short')).toHaveText('1 + 1');
    await link('Escapade').tap();
    await expect(page.locator('.project-brand h1')).toHaveText('Escapade');
    await button('Menu').tap();
    await expect(link('Configuration du projet')).toBeVisible();
    await button('Menu').tap();
    const iconPositions = () => page.locator('.project-nav > a:not(.pencil)').evaluateAll(links =>
      links.map(link => {
        const {x,y,width,height} = link.getBoundingClientRect();
        return [x+width/2,y+height/2];
      }));
    const initialPositions = await iconPositions();
    expect(initialPositions).toHaveLength(4);
    await link('Acteurs économiques').tap();
    await page.locator('.actor-tabs a').last().tap();
    await expect(page.locator('.actor-tabs [aria-current]')).toHaveText('Prestataires');
    const pencil = page.locator('.project-nav .pencil');
    const size = await pencil.boundingBox();
    const rail = await page.locator('.project-nav').boundingBox();
    await expect(pencil).toHaveCSS('background-color','rgb(135, 149, 156)');
    await expect(pencil).toHaveCSS('box-shadow', /rgb\(255, 208, 153\)/);
    expect(size.width).toBeCloseTo(48,0);
    expect(size.height).toBeCloseTo(48,0);
    expect(rail.y-size.y).toBeCloseTo(19,0);
    expect(size.x+size.width/2).toBeCloseTo(rail.x+rail.width/2,0);
    expect(await iconPositions()).toEqual(initialPositions);
    expect(await pencil.evaluate(el=>{
      const box=el.getBoundingClientRect();
      return el.contains(document.elementFromPoint(box.x+box.width/2,box.y+5));
    })).toBe(true);
    await page.screenshot({path:test.info().outputPath('crayon-mobile.png')});
    await page.locator('.project-nav .pencil').tap();
    await expect(page.locator('.project-nav .pencil')).toHaveAttribute('aria-pressed','true');
    await expect(pencil).toHaveCSS('background-color','rgb(0, 117, 95)');
    await link('Opérations').tap();
    await expect(link('Opérations')).toHaveAttribute('aria-current','page');
    expect(await iconPositions()).toEqual(initialPositions);
    for (const [name,value] of [['party','c1'],['kind','quote'],['item','1']]) {
      const field=page.locator('.doc-filters [name='+name+']');
      expect(await field.evaluate(el=>{
        const box=el.getBoundingClientRect();
        return document.elementFromPoint(box.x+box.width/2,box.y+box.height/2)===el;
      })).toBe(true);
      await field.selectOption(value);
    }
    await button('Rechercher').tap();
    await expect(page.locator('.op-name')).toHaveText('AUBERGE');
    // La relance depuis Opérations ne doit pas fermer la fiche ou effacer les filtres en cas d’échec.
    fixture(`$db->prepare("INSERT INTO fx_attempts VALUES ('manual:2025-03-02',?)")->execute([time()+30]);`);
    await page.locator('.op-trigger').tap();
    await button('Mettre à jour le cours OFDF').tap();
    await expect(page.getByRole('alert')).toContainText('02.03.2025');
    await expect(page.locator('select[name=party]')).toHaveValue('c1');
    await page.locator('.project-nav .pencil').tap();
    await page.locator('.op-trigger').tap();
    await page.getByLabel('Montant devisé').fill('180');
    await page.getByText('Accepté',{exact:true}).tap();
    await button('Enregistrer le devis').tap();
    await expect(page.getByRole('alert')).toContainText('Cours OFDF indisponible pour le 02.03.2025');
    fixture(`$db->prepare("UPDATE fx_attempts SET retry_after=? WHERE day='manual:2025-03-02'")->execute([time()+4]);`);
    const refresh = page.waitForRequest(r=>r.method()==='POST');
    await button('Mettre à jour le cours OFDF').tap();
    const sent = new URLSearchParams((await refresh).postData());
    expect([...sent.keys()].sort()).toEqual(['action','csrf','currency','date','refresh_rate']);
    await expect(page.getByRole('alert')).toContainText('Une demande vient déjà');
    await expect(page.getByText(/Nouvelle tentative automatique/)).toHaveCount(0);
    await expect(button('Mettre à jour le cours OFDF')).toBeEnabled();
    // Seule une action explicite relit le cours. Aucun envoi par minuterie.
    fixture(`(new Rates($db))->import('<wechselkurse><datum>28.02.2025</datum><gueltigkeit>01.03.2025,02.03.2025,03.03.2025</gueltigkeit>'
      . '<devise code="eur"><waehrung>1 EUR</waehrung><kurs>0.95</kurs></devise>'
      . '<devise code="usd"><waehrung>1 USD</waehrung><kurs>0.80</kurs></devise></wechselkurse>', '2025-03-01');`);
    await button('Mettre à jour le cours OFDF').tap();
    await expect(page.getByRole('status')).toContainText('1 EUR = 0.95 CHF',{timeout:8000});
    await expect(page.getByLabel('Montant devisé')).toHaveValue('180');
    await expect(page.getByLabel('Accepté',{exact:true})).toBeChecked();
    await expect(page.getByLabel('Libellé')).toHaveValue('Séjour');
    expect(fixture('echo $p->quotes(1)[1]["status"];')).toBe('pending');
    await button('Enregistrer le devis').tap();
    await expect(page.locator('.doc-line strong')).toHaveText('171');
    // Une dépense suit le même parcours. Changer de date efface le message.
    fixture(`$db->prepare("INSERT INTO fx_attempts VALUES ('2024-12-15',?),('manual:2024-12-15',?)")->execute([time()+900,time()+30]);`);
    await page.goto(url+'?p=1&page=spend&target=1');
    await page.locator('#payment [name=label]').fill('Billet');
    await page.locator('#payment [name=amount]').fill('12,50');
    await page.locator('#payment [name=currency]').selectOption('EUR');
    const day = page.locator('#payment [name=date]');
    await day.fill('15.12.2024');
    await button('Enregistrer la dépense').tap();
    await expect(page.getByRole('alert')).toContainText('15.12.2024');
    await button('Mettre à jour le cours OFDF').tap();
    await expect(page.getByRole('alert')).toContainText('Une demande vient déjà');
    await expect(page.getByText(/Nouvelle tentative automatique/)).toHaveCount(0);
    await day.fill('03.03.2025');
    await expect(page.getByText(/Nouvelle tentative automatique/)).toHaveCount(0);
    await button('Mettre à jour le cours OFDF').tap();
    await expect(page.getByRole('status')).toContainText('03.03.2025 · 1 EUR = 0.95 CHF');
    await expect(page.locator('#payment [name=amount]')).toHaveValue('12,50');
    expect(fixture('echo $db->query("SELECT COUNT(*) FROM movements")->fetchColumn();')).toBe('0');
    fixture(`$db->exec("INSERT INTO fx_daily VALUES ('2025-12-13','2025-12-12',92000000,81000000),
      ('2025-12-16','2025-12-15',88000000,80000000)");
      $db->prepare("INSERT INTO fx_attempts VALUES ('2025-12-15',?)")->execute([time()+900]);`);
    await day.fill('15.12.2025');
    await button('Enregistrer la dépense').tap();
    await expect(page.getByRole('status')).toContainText('Cours OFDF du 13.12.2025 utilisé');
    expect(fixture('echo $db->query("SELECT base_amount FROM movements")->fetchColumn();')).toBe('1150');
    for (const [title,issued,received] of [['Devis','Émis','Reçus'],['Factures','Émises','Reçues']]) {
      await link('Documents').tap();
      await link(title).tap();
      await expect(page.locator('.doc-line')).toHaveCount(2);
      await expect(page.locator('.piece-kind')).toHaveCount(2);
      await expect(page.locator('.piece-kind small')).toHaveCount(0);
      await expect(page.locator(title==='Devis' ? '.piece-type' : '.invoice-short').first()).toBeVisible();
      await expect(page.locator('table')).not.toContainText('.-');
      for (const side of [issued,received]) {
        await link(side).tap();
        await expect(page.locator('.op-name')).toHaveText(side===issued?'Lou':'AUBERGE');
        await page.getByRole('searchbox').fill(side===issued?'Lou':'Auberge');
        await button('Rechercher').tap();
        await page.locator('.doc-line').tap();
        await expect(page.locator('.paper')).toBeVisible();
        await link('Modifier').tap();
        await expect(page.locator('#document-form')).toBeVisible();
        await link('‹ '+title).tap();
        await expect(page.locator('.list-tabs [aria-current]')).toHaveText(side);
        await expect(page.getByRole('searchbox')).toHaveValue(side===issued?'Lou':'Auberge');
        expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
      }
      await page.screenshot({path:test.info().outputPath(title+'.png')});
    }
    await page.locator('.project-brand').tap();
    await expect(page.locator('.cash')).toBeVisible();
    // Simuler la fin du délai uniquement sur le serveur de test isolé.
    fixture(`
      session_save_path("$storage/sessions");
      foreach (glob("$storage/sessions/sess_*") as $path) {
        session_id(substr(basename($path),5));
        session_start();
        if (isset($_SESSION['expires'])) $_SESSION['expires']=time()-1;
        session_write_close();
      }
    `);
    await page.reload();
    await expect(button('Se connecter')).toBeVisible();
    const password = page.getByLabel('Mot de passe');
    await page.getByLabel('Adresse courriel ou identifiant').fill('mobile@example.invalid');
    await password.fill('Test!Mobile1');
    await expect(password).toHaveAttribute('type','password');
    await button('Afficher le mot de passe').tap();
    await expect(password).toHaveAttribute('type','text');
    await expect(password).toHaveValue('Test!Mobile1');
    await button('Masquer le mot de passe').tap();
    await expect(password).toHaveAttribute('type','password');
    await expect(password).toHaveValue('Test!Mobile1');
    await page.screenshot({path:test.info().outputPath('connexion-mobile.png')});
    await button('Se connecter').tap();
    await expect(page.locator('.cash')).toBeVisible();
    await expect(button('Se déconnecter')).toBeHidden();
    await button('Menu').tap();
    await expect(button('Se déconnecter')).toBeInViewport();
    await page.screenshot({path:test.info().outputPath('menu-deconnexion.png')});
    await button('Se déconnecter').tap();
    await expect(button('Se connecter')).toBeVisible();
    expect(errors).toEqual([]);
    expect(readFileSync(join(directory,'server-'+port+'.log'),'utf8')).not.toMatch(/PHP (?:Warning|Notice|Fatal error|Parse error)/);
  } finally {
    await page.close();
    try { run('stop'); } finally { rmSync(directory,{force:true,recursive:true}); }
  }
});

test('règlement des écarts de facture sur mobile et ordinateur', async ({page}, info) => {
  test.setTimeout(90000);
  page.setDefaultTimeout(8000);
  const directory = mkdtempSync(join(tmpdir(), 'gsa-reglement-'));
  const cwd = join(__dirname, '..');
  const env = {...process.env, MSA_PORT:'18144', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd, 'server', command + '.sh'), {env, encoding:'utf8'});
  const url = 'http://127.0.0.1:18144/';
  const button = name => page.getByRole('button', {name, exact:true});
  const goto = route => page.goto(url + '?p=1&page=' + route);
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.setViewportSize({width:320, height:760});
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('admin@example.invalid');
    await page.getByLabel('Mot de passe').fill('Test!123');
    await button('Créer mon compte administrateur').click();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require 'app/Accounts.php'; require 'app/Projects.php'; require 'app/Rates.php';
      $p = (new Accounts($storage))->projects(1);
      $p->createProject('Test', '100');
      $p->saveParticipant(1, 0, 'Lou', 'lou@example.invalid');
      $p->addBudgetItem(1, 'Repas', '120');
      $p->addBudgetItem(1, 'Rabais', '', accountNumber:'6900');
      $p->saveProvider(1, 0, 'Café', '100', 1);
    `],{cwd,env});
    const panel = page.locator('.payment-gap');
    await goto('spend&provider=1');
    await page.locator('#bill-match').selectOption('1');
    await page.locator('#payment [name=amount]').fill('90');
    await page.locator('#payment [name=label]').fill('Dîner');
    await button('Enregistrer la dépense').click();
    await expect(panel).toContainText('Reste à régler · 10 CHF');
    await panel.getByLabel('Non, solder la facture').check();
    await panel.locator('[name=reduction][value=yes]').check();
    await panel.locator('[name=discount]').fill('8');
    await panel.getByLabel('Compte de réduction').selectOption('2');
    await expect(panel.locator('output')).toContainText('gain de 2.00 CHF');
    await panel.screenshot({path:info.outputPath('reglement.png')});
    expect(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await button('Enregistrer la dépense').click();
    await expect(panel).toHaveCount(0);
    await goto('invoice&provider=1&doc=1&print=1');
    await expect(page.locator('.paper')).toContainText('Réduction obtenue');
    await expect(page.locator('.paper')).toContainText('Variation de change');
    await page.setViewportSize({width:1280, height:850});
    await goto('receive&target=1');
    await page.locator('#bill-match').selectOption('1');
    await page.locator('#payment [name=amount]').fill('95');
    await button('Enregistrer l’encaissement').click();
    await panel.getByLabel('Non, solder la facture').check();
    await panel.locator('[name=reduction][value=no]').check();
    await expect(panel.locator('output')).toContainText('perte de 5.00 CHF');
    await button('Enregistrer l’encaissement').click();
    await expect(panel).toHaveCount(0);
    await goto('claim&person=1&doc=1&print=1');
    await expect(page.locator('.paper')).toContainText('Variation de change');
    await expect(page.locator('.paper')).not.toContainText('Réduction accordée');
  } finally {
    try {run('stop')} finally {rmSync(directory, {force:true,recursive:true})}
  }
});

test('fiche économique des clients et fournisseurs, échéances et paiements', async ({browser}, info) => {
  test.setTimeout(90000);
  const page = await browser.newPage({viewport:{width:360,height:800},hasTouch:true,isMobile:true});
  page.setDefaultTimeout(7000);
  const directory = mkdtempSync(join(tmpdir(), 'gsa-fiche-'));
  const cwd = join(__dirname, '..');
  const env = {...process.env, MSA_PORT:'18150', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd, 'server', command + '.sh'), {env, encoding:'utf8'});
  const url = 'http://127.0.0.1:18150/?p=1&page=';
  const link = name => page.getByRole('link', {name,exact:true});
  const sheet = page.locator('.actor-sheet');
  const amounts = sheet.locator('.metrics strong');
  const select = label => sheet.locator('.metrics a').filter({hasText:label}).tap();
  const fits = async () => {
    expect(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    expect(await sheet.locator('.table-wrap').evaluate(el=>el.scrollWidth <= el.clientWidth)).toBe(true);
  };
  const data = code => execFileSync('php',['-r',`
    require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
    $p=(new Accounts($storage))->projects(1);
    $db=new PDO("sqlite:$storage/msa.sqlite");
    ${code}
  `],{cwd,env,encoding:'utf8'});
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto('http://127.0.0.1:18150/');
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('admin@example.invalid');
    await page.getByLabel('Mot de passe').fill('Test!123');
    await page.getByRole('button',{name:'Créer mon compte administrateur'}).tap();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    data(`
      $p->createProject('Escapade', debtors:'clients', creditors:'suppliers');
      $key=fn()=>bin2hex(random_bytes(16));
      $today=new DateTimeImmutable(Rates::today());
      $date=fn($days)=>$today->modify("$days days")->format('Y-m-d');
      $p->saveParticipant(1,0,'Lou Martin','lou@example.invalid','Lausanne','Note confidentielle');
      $p->saveParticipant(1,0,'Noa','noa@example.invalid');
      $p->saveClaim(1,1,0,'invoice','100','Billets',$date(-35),'',$key());
      $p->saveClaim(1,1,0,'invoice','80','Hôtel',$date(-1),'',$key());
      $p->saveClaim(1,1,0,'invoice','20.50','Visite',$date(0),'',$key());
      $p->saveClaim(1,1,0,'invoice','60','Train',$date(10),'',$key());
      $p->saveClaim(1,1,0,'invoice','40','Repas','','',$key());
      $p->saveClaim(1,1,0,'quote','50','Sortie','','pending',$key());
      $p->saveClaim(1,1,0,'quote','90','Location','','accepted',$key());
      $p->saveClaim(1,1,0,'quote','10','Musée','','refused',$key());
      $p->saveClaim(1,2,0,'quote','800','Autre client','','accepted',$key());
      $p->saveClaim(1,2,0,'invoice','600','Autre client','','',$key());
      $p->record(1,'receive',1,'15','2025-03-02','CHF','Deuxième',$key(),match:'1');
      $p->record(1,'receive',1,'40','2025-03-01','CHF','Premier',$key(),match:'1');
      $p->record(1,'receive',1,'5','2025-03-03','CHF','Réserve',$key());
      $p->addBudgetItem(1,'Transport','900');
      new Rates($db);
      $db->exec("INSERT INTO fx_daily VALUES ('2025-03-04','2025-03-04',80000000,95000000)");
      $p->saveProvider(1,0,'Transports du Lac','80',1,'Bus',$date(-95),'Vevey','Précisions internes');
      $p->saveInvoice(1,1,0,'75','Car',$date(-65),$key(),currency:'EUR',receivedOn:'2025-03-04');
      $p->saveQuote(1,0,1,1,'200','Excursion','accepted',$key(),currency:'EUR',receivedOn:'2025-03-04');
      $p->saveQuote(1,0,1,1,'70','Option','pending',$key(),currency:'EUR',receivedOn:'2000-01-01');
      $p->record(1,'spend',1,'125','2025-03-04','EUR','Virement',$key(),1,match:'auto');
      $p->createProject('Autre activité');
      $p->saveParticipant(2,0,'Ailleurs','autre@example.invalid');
      $db->exec("INSERT INTO users(email,password_hash) SELECT 'lecture@example.invalid',password_hash FROM users WHERE id=1;
          INSERT INTO project_access VALUES(1,2,'viewer')");
    `);
    await page.goto(url+'debitors');
    await link('Lou Martin').tap();
    const chevron = sheet.locator('summary');
    await expect(sheet.locator('.contact-info').first()).toBeHidden();
    await chevron.tap();
    await expect(sheet.getByText('Lausanne')).toBeVisible();
    await expect(sheet.getByText('lou@example.invalid')).toBeVisible();
    await expect(sheet.getByText('Note confidentielle')).toBeVisible();
    await chevron.tap();
    await expect(sheet.getByText('Note confidentielle')).toBeHidden();
    await expect(sheet.locator('table')).not.toContainText('Billets');
    await expect(sheet.locator('thead th')).toHaveText(['Référence','Échéance','Montant','Solde']);
    await expect(sheet.locator('tbody th a').first()).toHaveText('# 100000');
    await expect(amounts).toHaveText(['150','300.50','60','245.50']);
    await expect(sheet.locator('.actor-subtotal th')).toHaveText([
      'Retard de 31 à 60 jours','Retard de 1 à 30 jours','Échéance aujourd’hui','À échoir','Sans échéance'
    ]);
    await expect(sheet.locator('.actor-subtotal td')).toHaveText(['45','80','20.50','60','40']);
    await fits();
    await page.screenshot({path:info.outputPath('fiche-360.png'),fullPage:true});
    await sheet.locator('tbody th a').first().tap();
    await expect(page.locator('.paper')).toContainText('Billets');
    await link('‹ Fiche récapitulative').tap();
    await expect(sheet.getByRole('heading',{name:'Échéancier'})).toBeVisible();
    await select('Devisé');
    await expect(sheet.locator('.actor-subtotal')).toHaveCount(3);
    await expect(sheet.locator('thead th')).toHaveText(['Devis','Date','Montant']);
    await expect(sheet.locator('tbody th a')).toHaveText([/^# \d+$/, /^# \d+$/, /^# \d+$/]);
    await expect(sheet).not.toContainText('Autre client');
    await sheet.locator('tbody').filter({hasText:'Refusé'}).locator('a').tap();
    await expect(page.locator('.paper')).toContainText('Musée');
    await link('‹ Fiche récapitulative').tap();
    await expect(page).toHaveURL(/detail=quotes/);
    await select('Facturé');
    await expect(sheet.locator('tbody tr')).toHaveCount(5);
    await expect(sheet.locator('thead th')).toHaveText(['Facture','Date','Montant','Solde']);
    await expect(sheet.locator('tbody th a').first()).toHaveText(/^# \d+$/);
    await expect(sheet).not.toContainText('Autre client');
    await page.setViewportSize({width:320,height:740});
    await fits();
    await select('Encaissé');
    await expect(sheet.locator('thead th')).toHaveText(['Date','Référence','Montant','Solde']);
    await expect(sheet.locator('tbody td a').first()).toHaveText(/^# \d+$/);
    await expect(sheet.locator('tbody th')).toHaveText(['03.03.2025','02.03.2025','01.03.2025']);
    await expect(sheet.locator('tbody td:last-child')).toHaveText(['—','45','60']);
    await expect(sheet.locator('tbody td:nth-last-child(2)')).toHaveText(['5','15','40']);
    await expect(sheet.locator('tbody')).not.toContainText(/CHF|Premier|Deuxième|Réserve/);
    await fits();
    await page.screenshot({path:info.outputPath('paiements-320.png'),fullPage:true});
    await sheet.getByRole('link',{name:/01.03.2025/}).tap();
    await expect(page.locator('.paper')).toContainText('Premier');
    await link('‹ Fiche récapitulative').tap();
    await expect(page).toHaveURL(/detail=paid/);
    await link('Modifier la fiche').tap();
    await expect(page.getByLabel('Nom',{exact:true})).toHaveValue('Lou Martin');
    await link('‹ Fiche récapitulative').tap();
    await link('‹ Clients').tap();
    await link('Fournisseurs').tap();
    await link('TRANSPORTS DU LAC').tap();
    await chevron.tap();
    await expect(sheet.getByText('Vevey')).toBeVisible();
    await expect(sheet.getByText('Précisions internes')).toBeVisible();
    await chevron.tap();
    await expect(sheet.locator('tbody tr').last().locator('td').nth(1)).toHaveText('75 EUR');
    await fits();
    await expect(amounts).toHaveText(['160','140','100','40']);
    await expect(sheet.locator('.actor-subtotal th')).toHaveText(['Retard de 61 à 90 jours']);
    await expect(sheet.locator('tbody tr').last().locator('td').last()).toHaveText('40');
    await select('Versé');
    await expect(sheet.locator('tbody tr')).toHaveCount(1);
    await expect(sheet.locator('thead th')).toHaveText(['Date','Référence','Montant','Solde CHF']);
    await expect(sheet.locator('tbody td:nth-last-child(2)')).toHaveText('125 EUR');
    await expect(sheet.locator('tbody td:last-child')).toHaveText('40');
    await expect(sheet.locator('tbody td a')).toHaveText(/^# \d+$/);
    await sheet.locator('tbody td a').tap();
    await expect(page.locator('.paper')).toContainText('Virement');
    const related = page.locator('.paper').getByRole('link',{name:/Facture n°/});
    await expect(related).toHaveCount(2);
    await related.last().tap();
    await expect(page.locator('.paper')).toContainText('Car');
    await link('‹ Fiche récapitulative').tap();
    await expect(sheet.getByRole('heading',{name:'Versements'})).toBeVisible();
    await fits();
    await page.screenshot({path:info.outputPath('versement-eur-320.png')});
    await page.setViewportSize({width:1280,height:820});
    await page.screenshot({path:info.outputPath('paiements-1280.png')});
    await select('Facturé');
    await expect(sheet.locator('tbody tr td:nth-last-child(2)')).toHaveText(['80','75 EUR']);
    await sheet.locator('tbody a').first().click();
    await expect(page.locator('.paper')).toContainText('Facture reçue');
    await link('‹ Fiche récapitulative').click();
    await select('Devisé');
    await expect(sheet.locator('.metrics')).toContainText('1 devis sans cours');
    await expect(sheet.locator('table')).toContainText('70 EUR');
    await expect(sheet.locator('tr').filter({hasText:'En attente'}).locator('td')).toHaveText('70 EUR');
    await expect(sheet.locator('tbody tr:not(.actor-subtotal) td:last-child')).toHaveText(['200 EUR','70 EUR']);
    await expect(sheet.locator('tbody th a').first()).toHaveText('# 1');
    await sheet.locator('tbody').filter({hasText:'Accepté'}).locator('a').click();
    await expect(page.locator('.paper')).toContainText('Devis reçu');
    await link('‹ Fiche récapitulative').click();
    await expect(page).toHaveURL(/page=creditors&provider=1&detail=quotes/);
    expect((await page.goto(url+'debitors&person=3&detail=paid')).status()).toBe(404);
    await page.context().clearCookies();
    await page.goto('http://127.0.0.1:18150/');
    await page.getByLabel('Adresse courriel ou identifiant').fill('lecture@example.invalid');
    await page.getByLabel('Mot de passe',{exact:true}).fill('Test!123');
    await page.getByRole('button',{name:'Se connecter'}).click();
    await expect(page.locator('#tools')).toBeVisible();
    await page.goto(url+'debitors');
    await expect(page.getByText('Lecture seule')).toBeVisible();
    await link('Lou Martin').click();
    await expect(amounts).toHaveText(['150','300.50','60','245.50']);
    await expect(sheet).not.toContainText(/lou@example.invalid|Note confidentielle/);
    await chevron.click();
    await expect(sheet.getByText('Lausanne')).toBeVisible();
    await page.goto(url+'debitors&person=2&detail=invoices');
    await expect(chevron).toHaveCount(0);
    await page.goto(url+'debitors&person=1&detail=due');
    await expect(page.locator('.edit-toggle')).toHaveCount(0);
    await sheet.locator('tbody th a').first().click();
    await expect(page.locator('.paper')).toContainText('Billets');
    await expect(page.locator('.edit-toggle,#send-document')).toHaveCount(0);
    await link('‹ Fiche récapitulative').click();
    await select('Encaissé');
    await sheet.getByRole('link',{name:/01.03.2025/}).click();
    await expect(page.locator('.paper')).toContainText('Premier');
    await expect(page.locator('.edit-toggle')).toHaveCount(0);
    data(`$db->exec("UPDATE project_access SET role='sharing' WHERE user_id=2");`);
    expect((await page.goto(url+'debitors&person=1&detail=paid')).status()).toBe(403);
    await expect(sheet).toHaveCount(0);
  } finally {
    await page.close();
    try {run('stop')} finally {rmSync(directory, {force:true,recursive:true})}
  }
});

test('suppression de factures émises et reçues après détachement des paiements', async ({browser}, info) => {
  test.setTimeout(60000);
  const context = await browser.newContext({viewport:{width:320,height:760},isMobile:true,hasTouch:true});
  const page = await context.newPage();
  page.setDefaultTimeout(7000);
  const directory = mkdtempSync(join(tmpdir(), 'gsa-suppression-'));
  const cwd = join(__dirname, '..');
  const env = {...process.env, MSA_PORT:'18151', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd, 'server', command + '.sh'), {env, encoding:'utf8'});
  const url = 'http://127.0.0.1:18151/';
  const go = path => page.goto(url+'?p=1&page='+path);
  const removal = page.locator('.delete-invoice');
  const confirm = removal.getByRole('button',{name:'Confirmer la suppression'});
  const invoice = 'invoice&provider=1&doc=1&edit=1&from=register&side=c';
  try {
    const code = run('start').match(/[a-f0-9]{24}/)[0];
    await page.goto(url);
    await page.getByLabel('Code d’activation').fill(code);
    await page.getByLabel('Adresse courriel').fill('admin@example.invalid');
    await page.getByLabel('Mot de passe').fill('Test!123');
    await page.getByRole('button',{name:'Créer mon compte administrateur'}).tap();
    await expect(page.getByRole('heading',{name:'Mes activités'})).toBeVisible();
    await page.goto(url+'?page=updates');
    await expect(page.locator('.version strong')).toHaveText(/^\d{4}Q[1-4]\.\d{2,}$/);
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
      $p=(new Accounts($storage))->projects(1);
      $key=fn()=>bin2hex(random_bytes(16));
      $p->createProject('Essai');
      $p->saveParticipant(1,0,'Lou','lou@example.invalid');
      $p->saveClaim(1,1,0,'invoice','100','Erreur','','',$key());
      $p->addBudgetItem(1,'Train','300');
      $p->saveProvider(1,0,'Café','120',1,'Repas',file:Attachment::prepare(fopen("$app/icon-180.png",'rb')));
      $p->record(1,'spend',1,'30',Rates::today(),'CHF','Acompte',$key(),1,match:'1');
      $p->saveClaim(1,1,0,'quote','20','Devis','','pending',$key());
    `],{cwd,env,encoding:'utf8'});
    await go('debitors&edit=1');
    await page.locator('[data-debtor-edit="claim-1"]').tap();
    await expect(removal.locator('summary')).toBeVisible();
    await checkDocumentCounts(page, '.debtor-sheet .entry');
    await expect(confirm).toBeHidden();
    await removal.locator('summary').tap();
    await expect(removal).toContainText('Le numéro # 100000 restera réservé.');
    await confirm.scrollIntoViewIfNeeded();
    await page.screenshot({path:info.outputPath('suppression-320.png')});
    await confirm.tap();
    await expect(page.locator('#debtor-status')).toHaveText('Facture supprimée');
    await expect(page.locator('.debtor-sheet')).toBeHidden();
    await expect(page.locator('[data-debtor-edit="claim-1"]')).toHaveCount(0);
    expect((await go('claim&person=1&doc=1&edit=1')).status()).toBe(404);
    await go('claim&person=1&doc=2&edit=1');
    await expect(page.locator('.document-form')).toBeVisible();
    await checkDocumentCounts(page, '.documents');
    await expect(removal).toHaveCount(0);

    await page.setViewportSize({width:1280,height:850});
    await go(invoice);
    await checkDocumentCounts(page, '.documents');
    await removal.locator('summary').click();
    await expect(removal).toContainText('Non affecté');
    await expect(removal.locator('button')).toHaveCount(0);
    await removal.getByRole('link').click();
    await page.locator('#bill-match').selectOption('none');
    await page.getByRole('button',{name:'Enregistrer la modification',exact:true}).click();
    await expect(page.locator('#bill-match')).toHaveCount(0);
    // Une fiche ouverte dans un autre onglet doit respecter le remplacement puis la suppression du fichier.
    const preview = await context.newPage();
    await preview.goto(url+'?p=1&page='+invoice);
    const showFile = () => preview.locator('[data-view-file]').click();
    const closeFile = () => preview.locator('.file-viewer [data-close]').click();
    const image = preview.locator('.viewer-page img');
    await showFile();
    await expect.poll(()=>image.evaluate(img=>img.naturalWidth)).toBe(180);
    await closeFile();
    execFileSync('php',['-r',`
      require 'bootstrap.php'; require "$app/Accounts.php"; require "$app/Projects.php"; require "$app/Rates.php";
      $p=(new Accounts($storage))->projects(1);
      $p->saveInvoice(1,1,1,'120','Repas','',bin2hex(random_bytes(16)),1,Attachment::prepare(fopen("$app/icon-512.png",'rb')));
    `],{cwd,env});
    await showFile();
    await expect.poll(()=>image.evaluate(img=>img.naturalWidth)).toBe(512);
    await closeFile();
    await go(invoice);
    await removal.locator('summary').click();
    await expect(removal).toContainText('Le numéro # 100001 restera réservé.');
    await expect(removal).toContainText('La facture et son justificatif seront définitivement supprimés.');
    const file = await page.locator('.file-download').evaluate(a=>a.href);
    expect((await page.request.get(file)).status()).toBe(200);
    const fields = await removal.locator('form').evaluate(form=>Object.fromEntries(new FormData(form)));
    expect((await page.request.post(page.url(),{form:fields})).status()).toBe(403);
    await confirm.click();
    await expect(page).toHaveURL(/page=documents&report=invoices&side=c/);
    await expect(page.locator('main')).toContainText('Facture supprimée.');
    expect((await go(invoice)).status()).toBe(404);
    expect((await page.request.get(file)).status()).toBe(404);
    await showFile();
    await expect(preview.locator('.viewer-page')).toContainText('Aperçu indisponible');
    await expect(image).toHaveCount(0);
    await preview.close();
    await go('spend&doc=1&edit=1&from=ops');
    await expect(page.locator('#bill-match')).toHaveValue('none');
  } finally {
    await context.close();
    try {run('stop')} finally {rmSync(directory,{force:true,recursive:true})}
  }
});

test('indicateur pendant une installation lente et reprise après erreur', async ({page}, info) => {
  test.setTimeout(60000);
  const cwd = join(__dirname, '..');
  const directory = mkdtempSync(join(tmpdir(), 'gsa-installation-'));
  const env = {...process.env, MSA_PORT:'18145', MSA_STORAGE_DIR:directory, MSA_MAIL_TEST:'1'};
  const run = command => execFileSync(join(cwd, 'server', command + '.sh'), {env, encoding:'utf8'});
  const url = 'http://127.0.0.1:18145/?page=updates';
  // Afficher la vue réelle sans autoriser l’installation sur le serveur de développement.
  const render = state => execFileSync('php', ['-r', `
    require 'app/Accounts.php'; require 'app/ProjectIcons.php'; require 'app/Updates.php';
    define('APP_VERSION', trim(file_get_contents('app/VERSION')));
    $version = APP_VERSION; $project = null; $projectId = 0;
    $page = 'updates'; $email = 'admin@example.invalid'; $siteAdmin = true;
    $codeLogin = $local = false; $_SESSION['csrf'] = 'test';
    $candidate = $argv[1] === 'install' ? ['id'=>'test-id','version'=>'2027.1.08'] : null;
    $notice = $candidate ? 'La version 2027Q1.08 est disponible.' : '';
    $error = $argv[1] === 'error' ? 'Installation annulée.' : '';
    require 'app/view.php';
  `,state],{cwd,env,encoding:'utf8'});
  const requests = [];
  let release;
  try {
    run('start');
    await page.route(url, async route => {
      if (route.request().method() === 'GET') {
        return route.fulfill({contentType:'text/html; charset=utf-8', body:render('check')});
      }
      const data = new URLSearchParams(route.request().postData());
      requests.push(Object.fromEntries(data));
      await new Promise(resolve => { release = resolve });
      await route.fulfill({contentType:'text/html; charset=utf-8', body:render(data.get('action') === 'check' ? 'install' : 'error')});
    });
    // Chromium suspend les requêtes de sélecteurs pendant une navigation.
    // Observer l’affichage depuis la page jusqu’à la réponse du serveur.
    const states = [];
    page.on('console', message => {
      if (message.text().startsWith('install-test ')) states.push(JSON.parse(message.text().slice(13)));
    });
    await page.addInitScript(() => {
      document.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        const form = event.target;
        const panel = document.querySelector('.install-progress');
        function report() {
          console.log('install-test ' + JSON.stringify({
            visible:panel.getClientRects().length > 0, text:panel.innerText,
            disabled:form.querySelector('button').disabled, hidden:!form.getClientRects().length,
            overflow:document.documentElement.scrollWidth > innerWidth,
            blocked:!form.dispatchEvent(new Event('submit', {cancelable:true}))
          }));
        }
        requestAnimationFrame(report);
        setTimeout(report, 1500);
      });
    });
    const browser = await page.context().newCDPSession(page);
    const capture = async name => {
      const image = await browser.send('Page.captureScreenshot');
      writeFileSync(info.outputPath(name), Buffer.from(image.data, 'base64'));
    };
    const button = page.locator('main button[type=submit]');
    for (const width of [320,1200]) {
      requests.length = states.length = 0;
      await page.setViewportSize({width,height:720});
      await page.goto(url);
      await button.click({noWaitAfter:true});
      await expect.poll(()=>requests.length).toBe(1);
      await expect.poll(()=>states[0]?.text).toContain('Vérification des mises à jour');
      release();
      await expect(button).toHaveText('Installer la version 2027Q1.08');
      await button.click({noWaitAfter:true});
      await expect.poll(()=>requests.length).toBe(2);
      await expect.poll(()=>states.at(-1)?.text).toMatch(/Installation en cours…[\s\S]+00:0[1-9]/);
      expect(states.at(-1)).toMatchObject({visible:true, disabled:true, hidden:true, overflow:false, blocked:true});
      expect(states.at(-1).text).toContain('GSA 2027Q1.08');
      expect(requests[1]).toEqual({action:'install',csrf:'test',id:'test-id'});
      await capture('installation-' + width + '.png');
      release();
      await expect(page.getByRole('alert')).toHaveText('Installation annulée.');
      await expect(page.locator('.install-progress')).toBeHidden();
      await expect(button).toBeEnabled();
      expect(requests).toHaveLength(2);
    }
  } finally {
    release?.();
    try { run('stop') } finally { rmSync(directory,{force:true,recursive:true}) }
  }
});
