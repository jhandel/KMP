<?php
declare(strict_types=1);

namespace Reports\View\Cell;

use App\Model\Entity\Gathering;
use Cake\View\Cell;
use Reports\Services\GatheringReports;

/**
 * The Reports tab of a gathering: reports expected after it and reports filed about it that the viewer may see.
 */
class GatheringReportsCell extends Cell
{
    /**
     * List the viewer's rows.
     *
     * @param int $gatheringId Gathering id.
     * @param string|null $model Unused.
     * @param \App\Model\Entity\Gathering|null $host Gathering the host page loaded.
     * @return void
     */
    public function display(int $gatheringId, ?string $model = null, ?Gathering $host = null): void
    {
        $viewer = $this->request->getAttribute('identity');
        $rows = $viewer === null ? [] : (new GatheringReports())->forViewer($gatheringId, $viewer);
        $this->set(['rows' => $rows, 'gathering' => $host]);
    }
}
