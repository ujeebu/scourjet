package schedule

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"strings"
	"time"
)

// Command is the PHP side run as a command (no shell: its words split on spaces), bin/scourjet-refresh.php with its
// storage: Words + "schedules", Words + "start --dataset=D --occurrence=O". Each answers one JSON line on stdout.
type Command struct {
	Words   []string
	Timeout time.Duration // a call's longest (default 2m)
	Env     []string      // added to the service's environment
}

// NewCommand splits cmdline into its words.
func NewCommand(cmdline string) *Command {
	return &Command{Words: strings.Fields(cmdline)}
}

// Schedules runs `schedules`.
func (c *Command) Schedules(ctx context.Context) (Listing, error) {
	var l Listing
	err := c.run(ctx, &l, "schedules")
	return l, err
}

// Start runs `start --dataset=D --occurrence=O`.
func (c *Command) Start(ctx context.Context, dataset, occurrence string) (Started, error) {
	var s Started
	err := c.run(ctx, &s, "start", "--dataset="+dataset, "--occurrence="+occurrence)
	if err == nil && s.Result == "" {
		err = errors.New("PHP answered no result")
	}
	return s, err
}

func (c *Command) run(ctx context.Context, into any, args ...string) error {
	if len(c.Words) == 0 {
		return errors.New("no PHP command set")
	}
	timeout := c.Timeout
	if timeout <= 0 {
		timeout = 2 * time.Minute
	}
	cctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	cmd := exec.CommandContext(cctx, c.Words[0], append(append([]string{}, c.Words[1:]...), args...)...)
	cmd.Env = append(os.Environ(), c.Env...)
	var out, errOut bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errOut
	runErr := cmd.Run()
	// Its answer is its last line (the app may say more before it).
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	last := strings.TrimSpace(lines[len(lines)-1])
	var failed struct {
		Error string `json:"error"`
	}
	if runErr != nil {
		if last != "" && json.Unmarshal([]byte(last), &failed) == nil && failed.Error != "" {
			return errors.New(failed.Error)
		}
		return errString(args[0]+" failed ("+runErr.Error()+")", bytes.TrimSpace(append(errOut.Bytes(), out.Bytes()...)))
	}
	if err := json.Unmarshal([]byte(last), into); err != nil {
		return errString(args[0]+" answered no JSON", []byte(last))
	}
	return nil
}
