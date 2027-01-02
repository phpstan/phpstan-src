#!/usr/bin/env bash

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_parallel_orphaned_worker() {
	# A spawned worker inherits the listening socket of the main process. With
	# the main process gone, the worker used to connect to the socket it kept
	# open itself and to wait for a job forever. Forked workers close the
	# inherited socket, so forking is disabled here. The worker gets the PID of
	# the main process, because its own parent can be the shell it runs in.
	{
		bash -c 'MAIN_PID=$$ exec php -d disable_functions=pcntl_fork ../../bin/phpstan analyse --no-progress' > /dev/null 2>&1 && CODE=0 || CODE=$?
	} 2> /dev/null
	assert_same "137" "$CODE"
	assert_file_exists worker.pid

	WORKER_PID=$(cat worker.pid)
	WORKER="running"
	for _ in $(seq 1 150); do
		if ! kill -0 "$WORKER_PID" 2> /dev/null; then
			WORKER="stopped"
			break
		fi
		sleep 0.1
	done
	kill -9 "$WORKER_PID" 2> /dev/null || true
	assert_same "stopped" "$WORKER"
}
