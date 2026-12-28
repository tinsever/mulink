<?php

declare(strict_types=1);

namespace wcf\system\mulink;

use MuLink\Node;
use wcf\data\user\User;
use wcf\data\user\UserList;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\WCF;

/**
 * Zuordnung von Forenkonten zu Figuren bei Sicherung, Löschung und Auskunft.
 */
final class MulinkAccounts
{
    /**
     * Konten mit Figuren, damit eine Sicherung sie in einem anderen Forum oder in der eigenständigen Anwendung
     * wiederfindet.
     *
     * @return array<string, mixed>
     */
    public static function export(): array
    {
        $list = new UserList();
        $list->getConditionBuilder()->add('user_table.userID IN (SELECT account_id FROM ' . MulinkConnection::tablePrefix() . 'controller)');
        $list->sqlOrderBy = 'user_table.userID';
        $list->readObjects();

        return ['environment' => 'woltlab', 'accounts' => \array_values(\array_map(
            static fn (User $user): array => ['id' => (string)$user->userID, 'name' => $user->username, 'email' => $user->email, 'createdAt' => $user->registrationDate],
            $list->getObjects()
        ))];
    }

    /**
     * Ordnet Figuren nach dem Einspielen den Konten dieses Forums zu. Figuren ohne passendes Konto bleiben bestehen, die
     * Spielleitung kann sie neu zuordnen.
     *
     * @param array<string, mixed> $extra
     */
    public static function restore(Node $node, array $extra): void
    {
        $map = [];
        foreach (\is_array($extra['accounts'] ?? null) ? $extra['accounts'] : [] as $account) {
            if (!\is_array($account) || !\is_scalar($account['id'] ?? null)) {
                continue;
            }
            $userID = self::find($account);
            if ($userID !== null) {
                $map[(string)$account['id']] = (string)$userID;
            }
        }
        $links = $node->db->all('SELECT entity_id, account_id, since FROM {controller}');
        $node->db->run('DELETE FROM {controller} WHERE 1 = 1');
        foreach ($links as $link) {
            if (isset($map[$link['account_id']])) {
                $node->db->insertIfMissing('controller', ['account_id' => $map[$link['account_id']]] + $link);
            }
        }
        foreach ($node->db->all('SELECT id, account_id FROM {app} WHERE account_id IS NOT NULL') as $app) {
            $node->db->update('app', ['account_id' => $map[$app['account_id']] ?? null], ['id' => $app['id']]);
        }
        $node->audit()->reassign($map);
        // Alte Mitteilungen und persönliche Vorlieben gehören zu Konten der anderen Umgebung.
        $node->db->run('DELETE FROM {notification} WHERE 1 = 1');
        $node->db->run('DELETE FROM {preference} WHERE 1 = 1');
    }

    /**
     * Das Konto dieses Forums, das zu einem Konto aus der Sicherung gehört. Eine Adresse oder einen Namen kann sich vor
     * dem Umzug jeder sichern. Deshalb zählt eine Adresse nur, wenn das Forum sie sich bestätigen lässt, und ein Name nie.
     *
     * @param array<string, mixed> $account
     */
    private static function find(array $account): ?int
    {
        // Dieselbe Nummer und dieselbe Sekunde der Registrierung: Die Sicherung stammt aus diesem Forum.
        $user = new User((int)$account['id']);
        if ($user->userID && (string)$user->userID === (string)$account['id'] && (int)$user->registrationDate === (int)($account['createdAt'] ?? 0)) {
            return (int)$user->userID;
        }
        $email = \is_string($account['email'] ?? null) ? $account['email'] : '';
        $user = $email === '' ? null : User::getUserByEmail($email);
        if ($user === null || !$user->userID) {
            return null;
        }

        return (int)$user->userID === (int)WCF::getUser()->userID || ($user->mustSelfEmailConfirm() && $user->isEmailConfirmed()) ? (int)$user->userID : null;
    }

    /**
     * Löst die Zuordnung gelöschter Konten. Die Figuren selbst bleiben Teil der Spielwelt. Läuft ohne den Knoten.
     *
     * @param list<int> $userIDs
     */
    public static function detach(array $userIDs): void
    {
        if ($userIDs === []) {
            return;
        }
        WCF::getDB()->beginTransaction();
        foreach (['controller', 'notification', 'preference'] as $table) {
            $conditions = new PreparedStatementConditionBuilder();
            $conditions->add('account_id IN (?)', [\array_map(\strval(...), $userIDs)]);
            WCF::getDB()->prepare("DELETE FROM wcf1_mulink_{$table} {$conditions}")->execute($conditions->getParameters());
        }
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('account_id IN (?)', [\array_map(\strval(...), $userIDs)]);
        WCF::getDB()->prepare("UPDATE wcf1_mulink_audit SET account_id = '' {$conditions}")->execute($conditions->getParameters());
        WCF::getDB()->commitTransaction();
    }

    /**
     * Angaben für die Datenauskunft des Forums.
     *
     * @return array<string, mixed>
     */
    public static function report(User $user): array
    {
        $statement = WCF::getDB()->prepare('
            SELECT      entity.id, entity.name, entity.kind, entity.local_name, entity.created_at, controller.since, state.name AS state_name
            FROM        wcf1_mulink_controller controller
            INNER JOIN  wcf1_mulink_entity entity
            ON          entity.id = controller.entity_id
            INNER JOIN  wcf1_mulink_state state
            ON          state.id = entity.state_id
            WHERE       controller.account_id = ?
            ORDER BY    entity.name, entity.id');
        $statement->execute([(string)$user->userID]);
        $figures = \array_map(static fn (array $row): array => [
            'id' => $row['id'], 'name' => $row['name'], 'localName' => $row['local_name'], 'kind' => $row['kind'], 'state' => $row['state_name'], 'created' => (int)$row['created_at'], 'assigned' => (int)$row['since'],
        ], $statement->fetchAll(\PDO::FETCH_ASSOC));

        $statement = WCF::getDB()->prepare('SELECT title, body, created_at, read_at FROM wcf1_mulink_notification WHERE account_id = ? ORDER BY created_at, id');
        $statement->execute([(string)$user->userID]);

        return ['figures' => $figures, 'notifications' => \array_map(static fn (array $row): array => [
            'title' => $row['title'], 'message' => $row['body'], 'time' => (int)$row['created_at'], 'read' => $row['read_at'] === null ? null : (int)$row['read_at'],
        ], $statement->fetchAll(\PDO::FETCH_ASSOC))];
    }
}
