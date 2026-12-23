import { expect, test } from './support/fixtures';
import {
  api,
  CAMPAIGNS_PATH,
  deleteTemplate,
  deliverableTemplate,
  installed,
} from './support/operators';

test('published templates are private even when their IDs are known', async ({
  page,
  browser,
}) => {
  await page.goto(CAMPAIGNS_PATH);
  const title = 'Private template REST regression';
  const id = await deliverableTemplate(page, title);
  const visitor = await browser.newContext({
    storageState: { cookies: [], origins: [] },
  });
  try {
    for (const route of ['/wp/v2/cb_templates', `/wp/v2/cb_templates/${id}`]) {
      const url = new URL('/', page.url());
      url.searchParams.set('rest_route', route);
      const response = await visitor.request.get(url.toString());
      expect(response.status()).toBe(401);
      expect(await response.text()).not.toContain(title);
    }
    for (const query of [`?p=${id}`, `?post_type=cb_templates&p=${id}`]) {
      const url = new URL('/', page.url());
      url.search = query;
      const response = await visitor.request.get(url.toString());
      expect(await response.text()).not.toContain(title);
    }
    const authorized = await api<{ id: number }>(page, {
      path: `/wp/v2/cb_templates/${id}`,
    });
    expect(authorized.id).toBe(id);
  } finally {
    await visitor.close();
    await deleteTemplate(page, id);
  }
});

test('an administrator can disable every content source and reload the saved selection', async ({
  page,
}) => {
  const path = '/wp-admin/admin.php?page=campaignbridge-post-types';
  await page.goto(path);
  const toggles = page.locator(
    'input[type="checkbox"][name^="post_types[included_post_types___"]'
  );
  const initial = await toggles.evaluateAll(inputs =>
    inputs.map(input => (input as HTMLInputElement).checked)
  );
  expect(initial.length).toBeGreaterThan(0);
  try {
    for (const toggle of await toggles.all()) await toggle.setChecked(false);
    await page.getByRole('button', { name: 'Save Post Types' }).click();
    await expect(
      page.getByText('Post types configuration saved successfully!')
    ).toBeVisible();
    await page.reload();
    await expect(toggles.filter({ visible: true }).first()).toBeVisible();
    expect(
      await toggles.evaluateAll(inputs =>
        inputs.some(input => (input as HTMLInputElement).checked)
      )
    ).toBe(false);
    await page.goto(CAMPAIGNS_PATH);
    const response = await api<{ items: unknown[] }>(page, {
      path: '/campaignbridge/v1/post-types',
    });
    expect(response.items).toEqual([]);
  } finally {
    await page.goto(path);
    for (const [index, checked] of initial.entries()) {
      await toggles.nth(index).setChecked(checked);
    }
    await page.getByRole('button', { name: 'Save Post Types' }).click();
    await expect(
      page.getByText('Post types configuration saved successfully!')
    ).toBeVisible();
  }
});

test('sender defaults save and reset through accessible admin controls', async ({
  page,
}) => {
  await page.goto(CAMPAIGNS_PATH);
  const disposable = await installed(page, '/campaignbridge-e2e/v1/operators');
  if (process.env.CI) expect(disposable).toBe(true);
  test.skip(!disposable, 'Requires the isolated browser test fixture.');
  const path = '/wp-admin/admin.php?page=campaignbridge-settings&tab=general';
  await page.goto(path);
  const name = page.getByLabel(/^From name/u);
  const email = page.getByLabel(/^From email/u);
  const save = page.getByRole('button', { name: 'Save settings', exact: true });
  const initialName = await name.inputValue();
  const initialEmail = await email.inputValue();
  try {
    await name.fill('Quality regression sender');
    await email.fill('sender@example.test');
    await save.click();
    await expect(
      page.getByText('General settings saved.', { exact: true })
    ).toBeVisible();
    await expect(name).toHaveValue('Quality regression sender');
    await page.getByText('Advanced settings', { exact: true }).click();
    const reset = page.getByRole('button', {
      name: 'Reset sender defaults',
      exact: true,
    });
    await expect(reset).toBeVisible();
    page.once('dialog', dialog => dialog.accept());
    await reset.click();
    await expect(name).toHaveValue('');
    await expect(email).toHaveValue('');
  } finally {
    if (initialName && initialEmail) {
      await page.goto(path);
      await name.fill(initialName);
      await email.fill(initialEmail);
      await save.click();
      await expect(
        page.getByText('General settings saved.', { exact: true })
      ).toBeVisible();
    }
  }
});
