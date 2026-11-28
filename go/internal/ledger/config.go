package ledger

import (
	"fmt"
	"strconv"

	"github.com/jackc/pgx/v5/pgxpool"
)

// DefaultDatabase is the Go transport's database name when none is set.
const DefaultDatabase = "scourjet_go"

// Config is the pool configuration from the environment (env: a lookup, os.LookupEnv in the service):
//
//   - SJ_GO_DB_URL, a full connection string, when set;
//   - else ScourJet's own database settings, SCOURJET_V2_DB_HOST, _PORT, _USER and _PASSWORD (the env file PHP reads;
//     a host starting with / is a unix socket directory, peer authentication with no password), and the database
//     SJ_GO_DB_NAME (default scourjet_go).
//
// The password is never logged or returned in an error.
func Config(env func(string) (string, bool)) (*pgxpool.Config, error) {
	if dsn, ok := env("SJ_GO_DB_URL"); ok && dsn != "" {
		cfg, err := pgxpool.ParseConfig(dsn)
		if err != nil {
			return nil, fmt.Errorf("SJ_GO_DB_URL does not parse")
		}
		return cfg, nil
	}
	cfg, err := pgxpool.ParseConfig("")
	if err != nil {
		return nil, fmt.Errorf("the database settings do not parse")
	}
	get := func(k, def string) string {
		if v, ok := env(k); ok && v != "" {
			return v
		}
		return def
	}
	cfg.ConnConfig.Host = get("SCOURJET_V2_DB_HOST", "127.0.0.1")
	port, err := strconv.Atoi(get("SCOURJET_V2_DB_PORT", "5432"))
	if err != nil || port <= 0 || port > 65535 {
		return nil, fmt.Errorf("SCOURJET_V2_DB_PORT is not a port")
	}
	cfg.ConnConfig.Port = uint16(port)
	cfg.ConnConfig.User = get("SCOURJET_V2_DB_USER", "scourjet")
	cfg.ConnConfig.Password = get("SCOURJET_V2_DB_PASSWORD", "")
	cfg.ConnConfig.Database = get("SJ_GO_DB_NAME", DefaultDatabase)
	if cfg.ConnConfig.Host != "" && cfg.ConnConfig.Host[0] == '/' {
		cfg.ConnConfig.TLSConfig = nil
	}
	cfg.MaxConns = 16
	return cfg, nil
}
