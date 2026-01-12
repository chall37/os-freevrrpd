#!/bin/sh
#
# FreeVRRPd Netgraph Cleanup Script
#
# This script cleans up stale netgraph state left behind by freevrrpd.
# It should be called:
#   - On service stop (graceful cleanup)
#   - On service start (recovery from crash/power loss)
#
# Usage: cleanup.sh [--check-only]
#   --check-only: Only report stale state, don't clean up
#

CHECK_ONLY=0
if [ "$1" = "--check-only" ]; then
    CHECK_ONLY=1
fi

# Check if freevrrpd is running
FREEVRRPD_RUNNING=0
if pgrep -q freevrrpd; then
    FREEVRRPD_RUNNING=1
fi

# Find orphaned ngeth interfaces
NGETH_INTERFACES=$(ifconfig -l | tr ' ' '\n' | grep '^ngeth')
NGETH_COUNT=$(echo "$NGETH_INTERFACES" | grep -c '^ngeth' 2>/dev/null || echo 0)

# Find freevrrpd netgraph nodes (bridges and eifaces)
FREEVRRPD_NODES=$(ngctl list 2>/dev/null | grep freevrrpd | awk '{print $2}')
NODE_COUNT=$(echo "$FREEVRRPD_NODES" | grep -c 'freevrrpd' 2>/dev/null || echo 0)

# Report current state
if [ $CHECK_ONLY -eq 1 ]; then
    echo "freevrrpd running: $FREEVRRPD_RUNNING"
    echo "ngeth interfaces: $NGETH_COUNT"
    echo "netgraph nodes: $NODE_COUNT"
    if [ -n "$NGETH_INTERFACES" ]; then
        echo "ngeth list: $NGETH_INTERFACES"
    fi
    if [ -n "$FREEVRRPD_NODES" ]; then
        echo "node list: $FREEVRRPD_NODES"
    fi
    exit 0
fi

# If freevrrpd is running, don't clean up (unless forced)
if [ $FREEVRRPD_RUNNING -eq 1 ]; then
    echo "freevrrpd is running, skipping cleanup"
    exit 0
fi

# Clean up stale state
CLEANED=0

# Remove ngeth interfaces via netgraph
if [ -n "$NGETH_INTERFACES" ]; then
    for iface in $NGETH_INTERFACES; do
        echo "Removing ngeth interface: $iface"
        ngctl rmnode ${iface}: 2>/dev/null || true
        CLEANED=1
    done
fi

# Remove freevrrpd netgraph nodes (bridges)
if [ -n "$FREEVRRPD_NODES" ]; then
    for node in $FREEVRRPD_NODES; do
        echo "Removing netgraph node: $node"
        ngctl shutdown ${node}: 2>/dev/null || true
        CLEANED=1
    done
fi

# Verify cleanup
REMAINING_NGETH=$(ifconfig -l | tr ' ' '\n' | grep -c '^ngeth' 2>/dev/null || echo 0)
REMAINING_NODES=$(ngctl list 2>/dev/null | grep -c freevrrpd 2>/dev/null || echo 0)

if [ $REMAINING_NGETH -gt 0 ] || [ $REMAINING_NODES -gt 0 ]; then
    echo "Warning: Some netgraph state could not be cleaned up"
    echo "Remaining ngeth: $REMAINING_NGETH"
    echo "Remaining nodes: $REMAINING_NODES"
    exit 1
fi

if [ $CLEANED -eq 1 ]; then
    echo "Cleanup complete"
else
    echo "No stale state found"
fi

exit 0
