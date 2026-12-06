<?php
declare(strict_types=1);

namespace Officers\Services;

use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * The email address of an office at a branch, for office notifications (design section 10).
 *
 * In order: the current officer's assignment address (the primary officer before an Emergency Replacement);
 * the office's default contact address at the branch's domain, or failing that the department's domain, as the
 * branch officers list builds it; then the current officer's own email. A vacant office with no default
 * address has none.
 */
final class OfficeContactAddress
{
    use LocatorAwareTrait;

    /**
     * @var array<string, string|null>
     */
    private array $cache = [];

    /**
     * The address for an office at a branch, or null when there is none.
     */
    public function forSeat(int $officeId, int $branchId, ?DateTime $now = null): ?string
    {
        $key = $officeId . ':' . $branchId;
        if (array_key_exists($key, $this->cache) && $now === null) {
            return $this->cache[$key];
        }

        $holders = $this->fetchTable('Officers.Officers')->find('current', effectiveDate: $now)
            ->contain(['Members' => ['fields' => ['Members.id', 'Members.email_address']]])
            ->select([
                'Officers.id',
                'Officers.email_address',
                'Officers.is_emergency_replacement',
                'Officers.member_id',
            ])
            ->where(['Officers.office_id' => $officeId, 'Officers.branch_id' => $branchId])
            ->orderBy(['Officers.is_emergency_replacement' => 'ASC', 'Officers.start_on' => 'ASC'])
            ->all()
            ->toList();

        $address = null;
        foreach ($holders as $holder) {
            if ($this->valid((string)$holder->email_address)) {
                $address = trim((string)$holder->email_address);
                break;
            }
        }
        $address ??= $this->defaultAddress($officeId, $branchId);
        if ($address === null) {
            foreach ($holders as $holder) {
                $email = (string)($holder->member->email_address ?? '');
                if ($this->valid($email)) {
                    $address = trim($email);
                    break;
                }
            }
        }

        if ($now === null) {
            $this->cache[$key] = $address;
        }

        return $address;
    }

    /**
     * The office's default contact address at a branch: its contact name at the branch's domain, or at the
     * department's domain. Null when either part is missing.
     */
    public function defaultAddress(int $officeId, int $branchId): ?string
    {
        /** @var \Officers\Model\Entity\Office|null $office */
        $office = $this->fetchTable('Officers.Offices')->find()
            ->contain(['Departments' => ['fields' => ['Departments.id', 'Departments.domain']]])
            ->select(['Offices.id', 'Offices.default_contact_address', 'Offices.department_id'])
            ->where(['Offices.id' => $officeId])
            ->first();
        $contact = trim((string)($office->default_contact_address ?? ''));
        if ($contact === '') {
            return null;
        }
        // Some offices store a whole address; keep only the part before the @.
        $contact = explode('@', $contact)[0];
        $branch = $this->fetchTable('Branches')->find()
            ->select(['domain'])
            ->where(['id' => $branchId])
            ->enableHydration(false)
            ->first();
        $domain = trim((string)($branch['domain'] ?? ''));
        if ($domain === '') {
            $domain = trim((string)($office->department->domain ?? ''));
        }
        if ($domain === '') {
            return null;
        }
        $address = $contact . '@' . $domain;

        return $this->valid($address) ? $address : null;
    }

    /**
     * Whether a string is a usable email address.
     */
    private function valid(string $address): bool
    {
        return filter_var(trim($address), FILTER_VALIDATE_EMAIL) !== false;
    }
}
