LOCALBASE?=	/usr/local

install:
	mkdir -p $(DESTDIR)$(LOCALBASE)/sbin
	mkdir -p $(DESTDIR)$(LOCALBASE)/etc/rc.d
	mkdir -p $(DESTDIR)$(LOCALBASE)/share/man/man8
	cp ../build/sbin/freevrrpd $(DESTDIR)$(LOCALBASE)/sbin/
	cp ../build/etc/rc.d/freevrrpd $(DESTDIR)$(LOCALBASE)/etc/rc.d/
	cp ../build/share/man/man8/freevrrpd.8.gz $(DESTDIR)$(LOCALBASE)/share/man/man8/

plist:
	@echo "sbin/freevrrpd"
	@echo "etc/rc.d/freevrrpd"
	@echo "share/man/man8/freevrrpd.8.gz"
