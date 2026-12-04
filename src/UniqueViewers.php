<?php

namespace Michaelbelgium\Discussionviews;

use Flarum\Discussion\Discussion;
use Flarum\Http\SlugManager;
use Flarum\User\User;
use Illuminate\Support\Collection;
use Michaelbelgium\Discussionviews\Models\DiscussionView;

/**
 * Builds the list of distinct logged-in viewers of a discussion as plain arrays, most recent first.
 */
class UniqueViewers
{
    public const int DEFAULT_PAGE_SIZE = 50;
    public const int MAX_PAGE_SIZE = 100;

    public function __construct(private readonly SlugManager $slugManager) {}

    public function page(Discussion $discussion, User $actor, int $offset, int $limit): array
    {
        // First group views ...
        $lastVisits = DiscussionView::query()
            ->select('user_id')
            ->selectRaw('MAX(visited_at) as last_visit')
            ->where('discussion_id', $discussion->id)
            ->whereNotNull('user_id')
            ->groupBy('user_id');

        // ... then filter by visibility and order by last visit. Saves 15% - 25% of loading time
        $query = DiscussionView::query()
            ->fromSub($lastVisits, 'viewers')
            ->select('viewers.user_id')
            ->whereIn('viewers.user_id', User::query()->whereVisibleTo($actor)->select('id'))
            ->orderByDesc('viewers.last_visit')
            ->orderByDesc('viewers.user_id');

        $rows = (clone $query)
            ->selectRaw('COUNT(*) OVER () as total')
            ->offset($offset)
            ->limit($limit)
            ->get();

        // The window count only exists on returned rows; an empty page (limit 0 or offset past the end) needs a real count.
        $total = $rows->isEmpty()
            ? $query->toBase()->getCountForPagination()
            : (int) $rows->first()->total;

        return [
            'total' => $total,
            'viewers' => $this->viewers($rows->pluck('user_id'), $actor),
            'nextOffset' => $offset + $rows->count(),
        ];
    }


    private function viewers(Collection $userIds, User $actor): array
    {
        $users = User::query()
            ->whereVisibleTo($actor)
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        $slugDriver = $this->slugManager->forResource(User::class);

        return $userIds
            ->map(fn ($id) => $users->get($id))
            ->filter() // a user could have become invisible between both queries
            ->map(fn (User $user) => [
                'id' => (string) $user->id,
                'displayName' => $user->display_name,
                'slug' => $slugDriver->toSlug($user),
                'avatarUrl' => $user->avatar_url,
            ])
            ->values()
            ->all();
    }
}
