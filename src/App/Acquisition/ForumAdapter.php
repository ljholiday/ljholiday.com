<?php

declare(strict_types=1);

namespace LjHoliday\App\Acquisition;

use RuntimeException;

/**
 * Generic forums and independent communities that expose no platform-specific API: read-only,
 * via their own public RSS/Atom feed. $account['platform_base_url'] is the feed URL itself (a
 * forum's "account" here is really a read-only listening configuration, not a credentialed
 * identity); no credential, no publish, no reply -- community participation on a forum like
 * this stays a human decision this adapter only surfaces evidence for.
 */
final class ForumAdapter implements PlatformAdapter
{
    public function platformKey(): string
    {
        return 'forum';
    }

    public function capabilities(): array
    {
        return [PlatformCapability::SEARCH, PlatformCapability::DISCOVER, PlatformCapability::READ];
    }

    public function verifyAccount(array $account): array
    {
        try {
            $this->fetchItems($account);
        } catch (RuntimeException $exception) {
            return ['verified' => false, 'error' => $exception->getMessage()];
        }

        return ['verified' => true, 'error' => null];
    }

    public function search(array $account, string $query, int $limit = 20): array
    {
        $needle = trim(mb_strtolower($query));
        if ($needle === '') {
            throw new RuntimeException('A search query cannot be empty.');
        }

        $results = [];
        foreach ($this->fetchItems($account) as $item) {
            $haystack = mb_strtolower($item['title'] . ' ' . $item['body']);
            if (!str_contains($haystack, $needle)) {
                continue;
            }
            $results[] = $item;
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    public function publish(array $account, string $body): array
    {
        throw new RuntimeException('The generic forum adapter is read-only: it has no publish capability for any community.');
    }

    public function reply(array $account, string $inReplyToExternalPostId, string $body): array
    {
        throw new RuntimeException('The generic forum adapter is read-only: it has no reply capability for any community.');
    }

    /** @param array{platform_base_url: ?string} $account @return list<array{external_post_id: string, external_url: string, author_handle: string, body: string, published_at: string}> */
    private function fetchItems(array $account): array
    {
        $feedUrl = $account['platform_base_url'] ?? null;
        if (!is_string($feedUrl) || $feedUrl === '') {
            throw new RuntimeException('This forum has no platform_base_url (feed URL) configured.');
        }

        $curl = curl_init($feedUrl);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['accept: application/rss+xml, application/atom+xml, application/xml, text/xml'],
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException("Forum feed request could not be completed: {$error}");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Forum feed request failed (HTTP {$status}).");
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new RuntimeException('Forum feed did not parse as RSS or Atom XML.');
        }

        if (isset($xml->channel)) {
            return $this->rssItems($xml);
        }
        if ($xml->getName() === 'feed') {
            return $this->atomEntries($xml);
        }

        throw new RuntimeException('Forum feed is neither RSS 2.0 nor Atom.');
    }

    /** @return list<array{external_post_id: string, external_url: string, author_handle: string, body: string, published_at: string}> */
    private function rssItems(\SimpleXMLElement $xml): array
    {
        $items = [];
        foreach ($xml->channel->item ?? [] as $item) {
            $link = (string) $item->link;
            $items[] = [
                'external_post_id' => (string) ($item->guid ?: $link),
                'external_url' => $link,
                'author_handle' => (string) ($item->author ?? $item->children('dc', true)->creator ?? ''),
                'title' => (string) $item->title,
                'body' => (string) $item->description,
                'published_at' => (string) $item->pubDate,
            ];
        }

        return $items;
    }

    /** @return list<array{external_post_id: string, external_url: string, author_handle: string, body: string, published_at: string}> */
    private function atomEntries(\SimpleXMLElement $xml): array
    {
        $items = [];
        foreach ($xml->entry ?? [] as $entry) {
            $link = '';
            foreach ($entry->link ?? [] as $linkElement) {
                $link = (string) $linkElement['href'];
                break;
            }
            $items[] = [
                'external_post_id' => (string) ($entry->id ?: $link),
                'external_url' => $link,
                'author_handle' => (string) ($entry->author->name ?? ''),
                'title' => (string) $entry->title,
                'body' => (string) ($entry->summary ?: $entry->content),
                'published_at' => (string) ($entry->published ?: $entry->updated),
            ];
        }

        return $items;
    }
}
