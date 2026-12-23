import { expect, test } from './support/fixtures';
import {
  api,
  CAMPAIGNS_PATH,
  deleteTemplate,
  deliverableTemplate,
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
