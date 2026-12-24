import apiFetch from '@wordpress/api-fetch';

export interface PostItem {
  id: number | string;
  label?: string;
  title?: string | { rendered?: string };
  excerptPreview?: string;
}

/**
 * Default word cap for the excerpt preview.
 *
 * Keep in sync with `Rest_Constants::DEFAULT_EXCERPT_MAX_WORDS` (PHP).
 * The server clamps any value to [1, 500] (see Rest_Constants::EXCERPT_PREVIEW_MAX_WORDS).
 */
export const DEFAULT_EXCERPT_MAX_WORDS = 50;

export interface PostPage {
  items: PostItem[];
  has_more: boolean;
}

const postRequests = new Map<string, Promise<PostPage>>();

/**
 * Share post-selector requests across every card using the same post type.
 *
 * Only in-flight requests are shared. The entry is evicted once the request
 * settles so a later mount — template switching no longer reloads the page —
 * sees posts published since.
 */
export function fetchPosts(
  postType: string,
  maxWords = DEFAULT_EXCERPT_MAX_WORDS,
  page = 1,
  search = '',
  selectedId = 0
): Promise<PostPage> {
  const params = new URLSearchParams({
    post_type: postType,
    maxWords: String(maxWords),
    page: String(page),
    search,
    selected_id: String(selectedId),
  });
  const cacheKey = params.toString();
  const cached = postRequests.get(cacheKey);
  if (cached) {
    return cached;
  }

  const request = apiFetch<PostPage>({
    path: `/campaignbridge/v1/posts?${cacheKey}`,
  });

  const evict = () => {
    if (postRequests.get(cacheKey) === request) {
      postRequests.delete(cacheKey);
    }
  };

  // Settle handlers on both paths, so a rejection here is never unhandled.
  request.then(evict, evict);

  postRequests.set(cacheKey, request);
  return request;
}
