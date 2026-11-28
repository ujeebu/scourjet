package schedule

import (
	"fmt"
	"strconv"
	"strings"
	"sync"
	"time"
)

// A schedule's slots are as PHP's ScheduleEvaluator has always read them: daily at HH:MM, weekly on Mondays at HH:MM,
// monthly on the 1st at HH:MM, now in the schedule's IANA timezone (UTC unless it names one). The scheduler only ever
// looks at the most recent slot at or before now: after downtime, one catch-up run, never one per slot missed.
//
// Daylight saving: a slot whose wall time does not exist that day (02:30 on the night the clocks go forward) is at the
// next valid minute (03:00); a wall time that happens twice (02:30 on the night they go back) is one instant, so it runs
// once.

var (
	locMu sync.Mutex
	locs  = map[string]*time.Location{}
)

// Location is the IANA timezone name's location (cached); "" is UTC.
func Location(name string) (*time.Location, error) {
	if name == "" || strings.EqualFold(name, "utc") {
		return time.UTC, nil
	}
	locMu.Lock()
	defer locMu.Unlock()
	if l, ok := locs[name]; ok {
		return l, nil
	}
	l, err := time.LoadLocation(name)
	if err != nil {
		return nil, fmt.Errorf("timezone %q: %w", name, err)
	}
	locs[name] = l
	return l, nil
}

// ParseClock reads "HH:MM" (clamped to a day, as PHP clamps it).
func ParseClock(s string) (int, int) {
	parts := strings.SplitN(strings.TrimSpace(s), ":", 2)
	hh, _ := strconv.Atoi(parts[0])
	mm := 0
	if len(parts) == 2 {
		mm, _ = strconv.Atoi(parts[1])
	}
	return min(max(hh, 0), 23), min(max(mm, 0), 59)
}

// wall is the instant the wall clock of loc reads hh:mm on that day; in a gap (the clocks went forward over it), the next
// minute that exists.
func wall(loc *time.Location, y int, m time.Month, d, hh, mm int) time.Time {
	for i := 0; i < 24*60; i++ {
		minute := hh*60 + mm + i
		t := time.Date(y, m, d, minute/60, minute%60, 0, 0, loc)
		if t.Hour() == (minute/60)%24 && t.Minute() == minute%60 && t.Day() == d {
			return t
		}
	}
	return time.Date(y, m, d, hh, mm, 0, 0, loc)
}

// MostRecentSlot is the frequency's slot at or before now (false for a frequency it does not know).
func MostRecentSlot(frequency, clock string, loc *time.Location, now time.Time) (time.Time, bool) {
	hh, mm := ParseClock(clock)
	local := now.In(loc)
	y, m, d := local.Date()
	switch strings.ToLower(frequency) {
	case "daily":
		slot := wall(loc, y, m, d, hh, mm)
		if slot.After(now) {
			py, pm, pd := local.AddDate(0, 0, -1).Date()
			slot = wall(loc, py, pm, pd, hh, mm)
		}
		return slot, true
	case "weekly":
		back := (int(local.Weekday()) + 6) % 7 // days since Monday
		my, mm2, md := local.AddDate(0, 0, -back).Date()
		slot := wall(loc, my, mm2, md, hh, mm)
		if slot.After(now) {
			py, pm, pd := local.AddDate(0, 0, -back-7).Date()
			slot = wall(loc, py, pm, pd, hh, mm)
		}
		return slot, true
	case "monthly":
		slot := wall(loc, y, m, 1, hh, mm)
		if slot.After(now) {
			first := time.Date(y, m, 1, 12, 0, 0, 0, loc).AddDate(0, -1, 0)
			slot = wall(loc, first.Year(), first.Month(), 1, hh, mm)
		}
		return slot, true
	}
	return time.Time{}, false
}
