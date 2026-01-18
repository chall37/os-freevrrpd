#!/bin/sh
#
# Build script for os-freevrrpd plugin
#
# This script builds:
#   1. freevrrpd daemon package from port (requires FreeBSD + ports tree)
#   2. The plugin package with freevrrpd.pkg embedded
#
# Usage:
#   ./build.sh              # Build everything
#   ./build.sh plugin-only  # Skip freevrrpd build, use existing .pkg
#

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PORT_DIR="$SCRIPT_DIR/port"
EMBED_DIR="$SCRIPT_DIR/src/share/freevrrpd"
FREEVRRPD_PKG="$EMBED_DIR/freevrrpd.pkg"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

info() {
    printf "${GREEN}==>${NC} %s\n" "$1"
}

warn() {
    printf "${YELLOW}WARNING:${NC} %s\n" "$1"
}

error() {
    printf "${RED}ERROR:${NC} %s\n" "$1"
    exit 1
}

# Build freevrrpd unless plugin-only mode
if [ "$1" != "plugin-only" ]; then
    info "Building freevrrpd package..."

    # Check if we're on FreeBSD
    if [ "$(uname)" != "FreeBSD" ]; then
        error "Must build on FreeBSD. Use './build.sh plugin-only' with pre-built freevrrpd.pkg"
    fi

    # Check for ports tree
    if [ ! -f "/usr/ports/Mk/bsd.port.mk" ]; then
        error "FreeBSD ports tree not found at /usr/ports. Install with: portsnap fetch extract"
    fi

    # Copy our port to a temp location in /usr/ports
    TEMP_PORT="/usr/ports/net/freevrrpd-chall37"
    info "Installing port to $TEMP_PORT..."
    rm -rf "$TEMP_PORT"
    cp -R "$PORT_DIR" "$TEMP_PORT"

    # Build package
    cd "$TEMP_PORT"
    make clean
    make package

    # Find and copy the built package (ports puts it in /usr/obj)
    PKG_FILE=$(find /usr/obj/usr/ports/net/freevrrpd-chall37 -name "*.pkg" 2>/dev/null | head -1)
    if [ -z "$PKG_FILE" ]; then
        error "Package build failed - no .pkg file found"
    fi

    mkdir -p "$EMBED_DIR"
    cp "$PKG_FILE" "$FREEVRRPD_PKG"
    info "Package copied to $FREEVRRPD_PKG"

    # Cleanup
    make clean
    cd "$SCRIPT_DIR"
fi

# Verify freevrrpd.pkg exists
if [ ! -f "$FREEVRRPD_PKG" ]; then
    error "freevrrpd.pkg not found at $FREEVRRPD_PKG"
fi

info "freevrrpd.pkg ready: $(ls -lh "$FREEVRRPD_PKG" | awk '{print $5}')"

# Build plugin package
info "Building os-freevrrpd plugin..."

# Require OPNsense plugins repo structure
if [ ! -f "../../Mk/plugins.mk" ]; then
    error "Must be run from within OPNsense plugins repo (expecting ../../Mk/plugins.mk)"
fi

info "Building with OPNsense plugins.mk..."
make package

info "Build complete!"
