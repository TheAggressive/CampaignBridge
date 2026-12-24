import apiFetch from '@wordpress/api-fetch';

import { listTemplates } from '../../src/scripts/admin/campaigns/api';

describe('campaign template selection', () => {
  it('follows the WordPress REST next-page link to templates beyond the first 100', async () => {
    const firstPage = Array.from({ length: 100 }, (_, index) => ({
      id: index + 1,
      title: { rendered: `Template ${String(index + 1).padStart(3, '0')}` },
    }));
    const olderTemplate = {
      id: 101,
      title: { rendered: 'Archived &amp; updated' },
    };
    const next =
      'https://example.test/wp-json/wp/v2/cb_templates?per_page=100&page=2';
    const fetchPage = jest.fn(async options => {
      const page = new URL(options.url ?? options.path, next).searchParams.get(
        'page'
      );
      const isNext = page === '2';
      const items = isNext ? [olderTemplate] : firstPage;
      if (options.parse !== false) return items;
      return {
        json: async () => items,
        headers: {
          get: (header: string) =>
            header === 'link' && !isNext ? `<${next}>; rel="next"` : null,
        },
      };
    });
    apiFetch.setFetchHandler(fetchPage);

    const templates = await listTemplates('cb_templates');

    expect(templates).toHaveLength(101);
    expect(templates[0]).toEqual({ id: 101, title: 'Archived & updated' });
    expect(fetchPage).toHaveBeenCalledTimes(2);
  });
});
