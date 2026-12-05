<?php

declare(strict_types=1);

namespace OmniSocials\Resource;

use OmniSocials\Client;

/**
 * Ad creatives (`$client->ads->creatives`): the ad types of Ads > Creatives,
 * each with an example, and versions made in the workspace's brand. A make
 * gives 3 versions of one ad type; each made file is also in the media
 * Library, so a post or an ad draft can use it (put `media.url` in an ad of
 * `ads->drafts->create()`). Facts are never made up: a name, a quote, a
 * number, a price or a deadline only comes from your brief, the brand kit or
 * your posts; a missing fact shows as a [placeholder].
 *
 * A version (an `AdCreative`) has `id`, `batch_id`, `version`, `ad_type`,
 * `type_name`, `example_id`, `status` (`making`, `ready` or `failed`),
 * `asset` (`image`, `video` or `carousel`), `media` (null until ready:
 * `kind`, `url`, `width`, `height`, `duration_s`, `poster_url`, `cards` for
 * a carousel, `library_ids`), `ad_text` (`primary_text`, `headline`; or
 * null), `brief`, `error` (`code`, `message`; or null), `credits`, `source`
 * (`dashboard` or `api`) and `created_at`.
 */
class AdCreatives extends AbstractResource
{
    /**
     * `GET /ads/creatives/types` - the ad types you can make, each with one
     * example made for a made-up brand. `data` holds `items` (one example per
     * type; media urls are absolute), `taxonomy` (the word lists), `makes`
     * (per type: `asset`, `ratio`, `needs_picture`, `facts` = the brief must
     * hold the real facts, `cards`), `briefs` (a starting brief per type with
     * the workspace name), `blocked` (per type why it cannot be made on this
     * server right now; null = it can), `brand` (the name, website and
     * colours a make uses) and `pricing` (`versions_per_make`,
     * `credits_per_version`, `credits_per_make`). Requires `ads:read`.
     */
    public function types(): mixed
    {
        return $this->client->get('/ads/creatives/types');
    }

    /**
     * `POST /ads/creatives` - make 3 versions of one ad type in your brand.
     *
     * `ad_type` is a key of `makes` from `types()`; `brief` (up to 1,500
     * characters) says what the ad should say: start from `briefs[ad_type]`
     * and fill in its lines for the types that need facts; `example_id` (an
     * `items[].id` of the same type) picks the example to follow. Answers at
     * once (HTTP 202) with `batch_id`, `credits_used` and the 3 versions in
     * status `making`: read them with `list(['batch_id' => ...])` until each
     * is `ready` (usually 10 to 30 seconds) or `failed` (its credit is given
     * back).
     *
     * Costs 1 credit per version (3 per make) from the organisation's
     * balance: `402 insufficient_credits` when it is too low,
     * `429 too_many_makes` after 20 makes in an hour per workspace,
     * `503 copy_not_configured`, `pictures_not_configured` or `queue_failed`
     * when the make cannot start (nothing charged). Not retried after a 5xx,
     * a timeout or a lost connection (only after a 429): read the batch with
     * `list()` to see whether it started. Requires `ads:write` and the
     * `manage_ads` permission.
     *
     * @param array{ad_type: string, brief?: string, example_id?: string} $params
     */
    public function make(array $params): mixed
    {
        return $this->client->post('/ads/creatives', $params, Client::RETRY_RATE_LIMIT);
    }

    /**
     * `GET /ads/creatives` - the made versions of the workspace (by a person
     * or through the API), newest first, as `creatives` and `next_before`.
     * `batch_id` gives the 3 versions of one make; `limit` is 30 by default
     * and up to 60; `before` (a `created_at`, the `next_before` of the last
     * page) gives the next page. Requires `ads:read`.
     *
     * @param array{batch_id?: string, limit?: int, before?: string} $params
     */
    public function list(array $params = []): mixed
    {
        return $this->client->get('/ads/creatives', $this->queryParams($params));
    }

    /**
     * `GET /ads/creatives/:id` - one made version. Requires `ads:read`.
     */
    public function get(string $creativeId): mixed
    {
        return $this->client->get($this->creativePath($creativeId));
    }

    /**
     * `DELETE /ads/creatives/:id` - take a made version out of the list
     * (`data` is `['removed' => true]`). Its files stay in the media
     * Library, and an ad that uses it keeps it. A version that is still
     * `making` cannot be removed. Requires `ads:write` and the `manage_ads`
     * permission.
     */
    public function delete(string $creativeId): mixed
    {
        return $this->client->delete($this->creativePath($creativeId));
    }

    private function creativePath(string $creativeId): string
    {
        return '/ads/creatives/' . $this->encodePathSegment($creativeId);
    }
}
