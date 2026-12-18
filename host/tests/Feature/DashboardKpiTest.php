<?php

namespace Tests\Feature;

use Tests\TestCase;

/** KPI-01 */
class DashboardKpiTest extends TestCase
{
    public function test_counts_match_fixture_data(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org); // active + MFA
        $this->member($org, 'general');
        $this->member($org, 'general');
        $this->member($org, 'general', [], ['status' => 'inactive']);
        $this->member($org, 'general', [], ['locked_at' => now(), 'locked_until' => now()->addHour()]);
        $this->member($org, 'general', [], ['expires_at' => now()->subMinute()]);
        $this->member($org, 'general', [], ['status' => 'archived']);

        $k = $this->as($admin)->inertia()->get('/iam/dashboard')->assertOk()->json('props.metrics.kpis');
        $this->assertSame(6, $k['total'], 'archived users are excluded');
        $this->assertSame(3, $k['active']);
        $this->assertSame(1, $k['inactive']);
        $this->assertSame(1, $k['locked']);
        $this->assertSame(1, $k['expired']);
    }

    public function test_mfa_coverage_is_na_with_zero_denominator(): void
    {
        $org = $this->org();
        $role = $this->role($org, 'dash', ['iam.dashboard.view']);
        $viewer = $this->member($org, 'general', [[$role, [['property', $this->location($org, 'property', 'Empty Tower')]]]]);

        $mfa = $this->as($viewer)->inertia()->get('/iam/dashboard')->assertOk()->json('props.metrics.mfa');
        $this->assertNull($mfa['coverage']);
    }

    public function test_scoped_viewer_sees_only_scoped_counts_and_cache_does_not_leak(): void
    {
        $org = $this->org();
        $p1 = $this->location($org, 'property', 'Tower One');
        $p2 = $this->location($org, 'property', 'Tower Two');
        $worker = $this->role($org, 'worker', ['property.units.view']);
        $dash = $this->role($org, 'dash', ['iam.dashboard.view', 'iam.users.view']);
        $admin = $this->orgAdmin($org);
        $scoped = $this->member($org, 'general', [[$dash, [['property', $p1]]]]);
        $this->member($org, 'general', [[$worker, [['property', $p1]]]]);
        $this->member($org, 'general', [[$worker, [['property', $p2]]]]);
        $this->member($org, 'general', [[$worker, [['property', $p2]]]]);

        $all = $this->as($admin)->inertia()->get('/iam/dashboard')->json('props.metrics.kpis.total');
        $mine = $this->as($scoped)->inertia()->get('/iam/dashboard')->json('props.metrics.kpis.total');
        $this->assertSame(5, $all);
        $this->assertSame(2, $mine, 'the scoped viewer and the Tower One worker');

        $other = $this->org('other', 'Other Org');
        $otherAdmin = $this->orgAdmin($other);
        $this->assertSame(1, $this->as($otherAdmin)->inertia()->get('/iam/dashboard')->json('props.metrics.kpis.total'));
    }

    public function test_login_trend_is_zero_filled_for_seven_local_days(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $trend = $this->as($admin)->inertia()->get('/iam/dashboard')->json('props.metrics.login_trend');
        $this->assertCount(7, $trend);
        $this->assertSame(now('Asia/Dhaka')->toDateString(), end($trend)['date']);
    }
}
