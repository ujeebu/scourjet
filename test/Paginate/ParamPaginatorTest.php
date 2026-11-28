<?php
namespace App\Test\Paginate;

use App\Lib\Harvester\Paginate\ParamPaginator;
use PHPUnit\Framework\TestCase;

class ParamPaginatorTest extends TestCase
{
    public function test_increments_existing_param_or_appends(): void
    {
        $p = new ParamPaginator();
        $this->assertSame('https://x.test/list?page=2', $p->next('https://x.test/list?page=1', 1));
        $this->assertSame('https://x.test/list?page=2', $p->next('https://x.test/list', 1));
        $this->assertSame(
            'https://x.test/r.php?pageNum_Re_av=3&a=b',
            $p->next('https://x.test/r.php?pageNum_Re_av=2&a=b', 2),
        );
    }
}
