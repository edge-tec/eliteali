<?php
/**
 * SeoInternalLinker
 * Internal linking suggestion engine and broken link detector.
 */

class SeoInternalLinker {
    /**
     * Get contextual internal link suggestions for an offer or news post
     */
    public static function getRelatedLinks(string $category = '', int $excludeId = 0, int $limit = 5): array {
        $pdo = db();
        $links = [];

        try {
            if (!empty($category)) {
                $stmt = $pdo->prepare("SELECT id, name, category FROM offers WHERE category=? AND id != ? AND status='active' ORDER BY id DESC LIMIT ?");
                $stmt->bindValue(1, $category, PDO::PARAM_STR);
                $stmt->bindValue(2, $excludeId, PDO::PARAM_INT);
                $stmt->bindValue(3, $limit, PDO::PARAM_INT);
                $stmt->execute();
                while ($row = $stmt->fetch()) {
                    $links[] = [
                        'title' => $row['name'],
                        'url' => '/offer/' . $row['id'],
                        'type' => 'Offer'
                    ];
                }
            }

            // Fallback top legal/informational pages
            if (count($links) < $limit) {
                $links[] = ['title' => 'Terms of Service', 'url' => '/terms-of-service', 'type' => 'Legal'];
                $links[] = ['title' => 'Privacy Policy', 'url' => '/privacy-policy', 'type' => 'Legal'];
                $links[] = ['title' => 'Anti-Fraud Policy', 'url' => '/anti-fraud-policy', 'type' => 'Legal'];
            }
        } catch (Exception $e) {}

        return array_slice($links, 0, $limit);
    }
}
