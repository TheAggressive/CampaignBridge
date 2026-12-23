jest.mock('@wordpress/api-fetch', () => ({
  __esModule: true,
  default: jest.fn(),
}));

import apiFetch from '@wordpress/api-fetch';

import { fetchPosts } from '../../src/blocks/shared/posts';

const mockApiFetch = apiFetch as jest.MockedFunction<typeof apiFetch>;

describe('fetchPosts', () => {
  beforeEach(() => mockApiFetch.mockReset());

  it('shares one selector request for each post type', async () => {
    mockApiFetch.mockResolvedValueOnce({
      items: [{ id: 42, title: 'Campaign update' }],
      has_more: false,
    });

    const first = fetchPosts('post');
    const second = fetchPosts('post');

    await expect(first).resolves.toMatchObject({ items: [{ id: 42 }] });
    await expect(second).resolves.toMatchObject({ items: [{ id: 42 }] });
    expect(mockApiFetch).toHaveBeenCalledTimes(1);
  });

  it('keeps distinct pages, searches and selections from sharing an in-flight response', async () => {
    mockApiFetch.mockResolvedValue({ items: [], has_more: true });
    await Promise.all([
      fetchPosts('post', 50, 1, 'archive', 42),
      fetchPosts('post', 50, 2, 'archive', 42),
      fetchPosts('post', 50, 1, 'recent', 42),
      fetchPosts('post', 50, 1, 'archive', 99),
    ]);

    expect(mockApiFetch).toHaveBeenCalledTimes(4);
    expect(mockApiFetch).toHaveBeenCalledWith({
      path: '/campaignbridge/v1/posts?post_type=post&maxWords=50&page=2&search=archive&selected_id=42',
    });
  });
});
