

# 2002

\<h2\>8/14/2002\</h2\>  
\<p\>

\<p\>  
\</center\>  
\<h3\>  
Last Weeks Solutions  
\</h3\>  
  Started weekly reports. Will try to do one every tuesday or wednesday.  
\<h3\>  
This Weeks Challenges  
\</h3\>  
    
\<P\>  
\<h2\>graphics\</h2\>  
Got groovy "please wait" jpeg from kiosk disk.    
convert \-size 800x600 file.jpg \-resize 640x480 \-colors 15 file.xpm    
gzip file.xpm    
\<hr\>  
\<h2\>notes\</h2\>  
\<h3\>freebsd\</h3\>  
\---+freebsd  
Change pager to less.    
\~.login   

\---+blackbox

get rpm    
\# rpm \-ivh blackbox-0.65.0-1.i586.rpm

\---++style  
add to style    
rootCommand: esetroot \~/user/backgrounds/wallpaper.png    
rootCommand:    bsetbg \--full \~/.blackbox/backgrounds/mdsunset2.jpg  

This actually works. Requires xloadimage    
rootCommand: bsetroot \-solid rgb:18/61/b6    
rootCommand: xloadimage \-onroot /home/kiosk/wallpaper.jpg  

/usr/share/blackbox/menu    
\<pre\>  
\[begin\] (Blackbox)  
  \[exec\] (xterm)    {xterm \-ls}  
  \[restart\] (Restart)  
\[end\]  
\</pre\>

/usr/share/blackbox/styles/Kiosk    
   \* \[\[%ATTACHURL%/Kiosk\]\[Kiosk\]\]:  
   \* \<a href="http://twiki.connor.nscc.sccd.ctc.edu/twiki/pub/ITS/KioskNotes/Kiosk"\>kiosk \</a\>

lose the panel    
set a background (done)    
With:    
rootCommand: bsetroot \-solid rgb:ff/61/b6    
rootCommand: xloadimage \-onroot \-center /home/kiosk/wallpaper.jpg    
in /usr/share/blackbox/styles/Kiosk    
\# vga=xxx sets the framebuffer console to a specific resolution.    
\# Here is a table you can use so it can help you decide    
\# what resolution you want to use:    
\#   colour      depth   | 640x480  800x600  1024x768 1280x1024    
\#   256      (8bit)   |  769      771       773      775    
\#   32000      (15bit)   |  784      787       790      793    
\#   65000      (16bit)   |  785      788       791      794    
\#   16.7 Mill.   (24bit)   |  786      789       792      795    
\<p\>

Download acrobat reader for linux    
Install    
edit /usr/local/Acrobat5/bin/acroread    
add: LANG=C; export LANG to the top of the file  

Tried this:    
Copy nppdf.so to your Mozilla plugins directory, and ensure a copy of (or symlink to) acroread is in your PATH    
Bailed  

Tried:    
preferences/helper apps/blah, blah.    
No good.  

All this works on strike but not on kiosk\_test    
On kiosk\_test:  
   \* acroread opens from the command line and can open a file.    
   \* Mozilla asks what to use to open application type pdf, downloads the file to /tmp and that's all folks.  

Gave up for now  

%RED%  
This doesn't work yet    
mozilla prefs  
   \* mkdir /home/prefs  
/home/prefs/get\_prefs.sh:    
ls /home/kiosk/.mozilla/default | xargs cp /home/kiosk/.mozilla/default/{}/prefs.js /home/prefs    
/home/prefs/prefs.sh:    
ls /home/kiosk/.mozilla/default | xargs cp /home/prefs/prefs.js /home/kiosk/.mozilla/default/{}/prefs.js    
At the top of /usr/bin/mozilla add /home/prefs/prefs.sh    
%ENDCOLOR%

In bourne shell style, as in /bin/sh, bash, ksh, and zsh):\<p\>  
   
        alias lf="ls \-FA"    
        alias ll="ls \-lA"    
        alias su="su \-m"    
   
In csh or tcsh, these would be\<p\>  
   
        alias lf ls \-FA    
        alias ll ls \-lA    
        alias su su \-m  

\<h2\>8/21/2002\</h2\>  
\<p\>

\<p\>  
\</center\>  
\<h3\>  
Last Weeks Solutions  
\</h3\>  
Hmmm...  
  Managed to get the right mouse configuration on scamp.  
  Installed all the software I think I need on snort. Snort is roadworthy\!  
  Had out of town company which was really fun but ate up all of four days.  
  Hope to get more done this week.   
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Prepare for my CCNA. (three weeks?)  
  Apache2 configuration on snap w/ PHP.  
  Read FreeBSD handbook. Move web server to snap.  
  BIND9 on snap? or somewhere in here for local resolution.  
\<P\>  
\<center\>

\<h2\>8/28/2002\</h2\>  
\</center\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
Got the Transcender for the CCNA. The usuall dismal failure on the first try.  
  O.K. Maybe four weeks.  
  Have not looked at Apache.  
  Spent a couple days devising and manufacturing stainless steel jesses for Shredder.  
  With some success. We went for a walk outside last night. I could get used to that.  
  Read about half of my FreeBSD Handbook. One more week.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Email this report to my buds.  
  BIND9 somewhere on this network. Configure elonn.com's primary name server on site  
  and use drizzle for secondary. Sound easy?  
    
\<P\>  
\<center\>

\<h2\>9/4/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
A mail server will have to wait for a little while.  
  BIND9 and Apache2 are also waiting to fit in.  
  The plan has changed from getting a job and having fun with my network to getting elonn.com out of the server closet and into   
the real world. If they won't give me a job, I'll make one.  
  As far as solutions:  
  Added a PIII 450 to the rack from a garage sale. Welcome stomp. Stomp will likely be the main web server.  
  Started the process of drafting a business plan.  
  Continued working on my CCNA cert. Anyone have a cisco router I could borrow?  
  Made a leash for Shredder. He does'nt really like it, but it sure is nice to be able to go out with him.  
  Added backup power to the tool box. 5K generator.  
  Did a massive cleaning of the shop.  
  Fixed the copier.  
  Had a nice weekend with some buds.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Continue study for CCNA.  
  Continue work on business plan.  
  Start to make stomp a web server.  
  That should just about fill up this week.  
    
\<P\>  
\<center\>  
		  
\<h2\>9/11/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
O.K. Still looking for a job.  
  Aquired business plan software.  
  Put a hard drive in stomp and installed FreeBSD.  
  Snap now runs apache2 with php.  
  Migrated web server to snap.  
  Samba, local and network printers now work\!  
  Some NFS. The redhat box is still being difficult.  
  More CCNA.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Continue study for CCNA.  
  Continue work on business plan.  
  Continue to make stomp a web server.  
  Stomp and snap will be mirrored failover servers using the RAID1 volume on scamp for data.  
  That should just about fill up this week.  
    
		  
\<h2\>9/18/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
MySQL on scamp. Accounts can access from snap.  
  The SAGE meeting was informative. Subject time management. A timely presentation.  
  As a result, I put a couple tools back into place.  
  Business plan is going slow as job hunting has taken priority.  
  ODBC for OpenOffice front end to MySQL. Wow, that was fun. I'm not sure this is ready for prime   
time.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
I have to figure out how to disable swap delete/backspace before I go crazy or do some real damage.  
  Mostly find a job. Can't start a company with out some cash flow. Can't do anything if the   
bills   
are'nt paid.    
  

\<h2\>10/23/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
O.K. Sorta monthly report?  
    
Job search yielded one interview at North Seattle Community College for a part time low or no pay job as Desktop Technician.  
    
Added GNU SVG apps to skill set.  
    
Added scanner to network.  
    
Upgraded scamp to RedHat 7.3.  
    
Had a devil of a time preserving the RAID volume. Turned out there was nothing to worry about. If one has a software RAID volume and does not format it during an install, one still has a software RAID volume. Very cool, but stated NOWHERE in the documentation.  
    
Samba printers on network. Added more NFS mounts so there is at least one common directory on each machine.  
    
Rewrote resume.  
    
Mark, Richie and Lonn did some more work on a-carpenter.com.  
    
Added three ip's to wan side for a total of four. Two for primary and secondary DNS. One for webservers and one for private LAN.  
    
Did a little hardware work for others.  

    
\<h3\>  
This Weeks Challenges  
\</h3\>  
DNS\!  
    
Build two nameservers (BIND9?) and zone files and register with whoever and take control of namespace.  
    
Keep looking for a better job.  
    
Gear up for Troll-a-ween.  
    
Work on an online portfolio.  
    
Use online portfolio to fill out the services section as an example of our product.  
    
That should do it for another week.  
  

\<h2\>8/14/2002\</h2\>  
\<p\>

\<p\>  
\</center\>  
\<h3\>  
Last Weeks Solutions  
\</h3\>  
  Started weekly reports. Will try to do one every tuesday or wednesday.  
\<h3\>  
This Weeks Challenges  
\</h3\>  
    
\<P\>  
\<h2\>graphics\</h2\>  
Got groovy "please wait" jpeg from kiosk disk.    
convert \-size 800x600 file.jpg \-resize 640x480 \-colors 15 file.xpm    
gzip file.xpm    
\<hr\>  
\<h2\>notes\</h2\>  
\<h3\>freebsd\</h3\>  
\---+freebsd  
Change pager to less.    
\~.login   

\---+blackbox

get rpm    
\# rpm \-ivh blackbox-0.65.0-1.i586.rpm

\---++style  
add to style    
rootCommand: esetroot \~/user/backgrounds/wallpaper.png    
rootCommand:    bsetbg \--full \~/.blackbox/backgrounds/mdsunset2.jpg  

This actually works. Requires xloadimage    
rootCommand: bsetroot \-solid rgb:18/61/b6    
rootCommand: xloadimage \-onroot /home/kiosk/wallpaper.jpg  

/usr/share/blackbox/menu    
\<pre\>  
\[begin\] (Blackbox)  
  \[exec\] (xterm)    {xterm \-ls}  
  \[restart\] (Restart)  
\[end\]  
\</pre\>

/usr/share/blackbox/styles/Kiosk    
   \* \[\[%ATTACHURL%/Kiosk\]\[Kiosk\]\]:  
   \* \<a href="http://twiki.connor.nscc.sccd.ctc.edu/twiki/pub/ITS/KioskNotes/Kiosk"\>kiosk \</a\>

lose the panel    
set a background (done)    
With:    
rootCommand: bsetroot \-solid rgb:ff/61/b6    
rootCommand: xloadimage \-onroot \-center /home/kiosk/wallpaper.jpg    
in /usr/share/blackbox/styles/Kiosk    
\# vga=xxx sets the framebuffer console to a specific resolution.    
\# Here is a table you can use so it can help you decide    
\# what resolution you want to use:    
\#   colour      depth   | 640x480  800x600  1024x768 1280x1024    
\#   256      (8bit)   |  769      771       773      775    
\#   32000      (15bit)   |  784      787       790      793    
\#   65000      (16bit)   |  785      788       791      794    
\#   16.7 Mill.   (24bit)   |  786      789       792      795    
\<p\>

Download acrobat reader for linux    
Install    
edit /usr/local/Acrobat5/bin/acroread    
add: LANG=C; export LANG to the top of the file  

Tried this:    
Copy nppdf.so to your Mozilla plugins directory, and ensure a copy of (or symlink to) acroread is in your PATH    
Bailed  

Tried:    
preferences/helper apps/blah, blah.    
No good.  

All this works on strike but not on kiosk\_test    
On kiosk\_test:  
   \* acroread opens from the command line and can open a file.    
   \* Mozilla asks what to use to open application type pdf, downloads the file to /tmp and that's all folks.  

Gave up for now  

%RED%  
This doesn't work yet    
mozilla prefs  
   \* mkdir /home/prefs  
/home/prefs/get\_prefs.sh:    
ls /home/kiosk/.mozilla/default | xargs cp /home/kiosk/.mozilla/default/{}/prefs.js /home/prefs    
/home/prefs/prefs.sh:    
ls /home/kiosk/.mozilla/default | xargs cp /home/prefs/prefs.js /home/kiosk/.mozilla/default/{}/prefs.js    
At the top of /usr/bin/mozilla add /home/prefs/prefs.sh    
%ENDCOLOR%

In bourne shell style, as in /bin/sh, bash, ksh, and zsh):\<p\>  
   
        alias lf="ls \-FA"    
        alias ll="ls \-lA"    
        alias su="su \-m"    
   
In csh or tcsh, these would be\<p\>  
   
        alias lf ls \-FA    
        alias ll ls \-lA    
        alias su su \-m  

\<h2\>8/21/2002\</h2\>  
\<p\>

\<p\>  
\</center\>  
\<h3\>  
Last Weeks Solutions  
\</h3\>  
Hmmm...  
  Managed to get the right mouse configuration on scamp.  
  Installed all the software I think I need on snort. Snort is roadworthy\!  
  Had out of town company which was really fun but ate up all of four days.  
  Hope to get more done this week.   
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Prepare for my CCNA. (three weeks?)  
  Apache2 configuration on snap w/ PHP.  
  Read FreeBSD handbook. Move web server to snap.  
  BIND9 on snap? or somewhere in here for local resolution.  
\<P\>  
\<center\>

\<center\>  
\<h2\>8/28/2002\</h2\>  
\</center\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
Got the Transcender for the CCNA. The usuall dismal failure on the first try.  
  O.K. Maybe four weeks.  
  Have not looked at Apache.  
  Spent a couple days devising and manufacturing stainless steel jesses for Shredder.  
  With some success. We went for a walk outside last night. I could get used to that.  
  Read about half of my FreeBSD Handbook. One more week.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Email this report to my buds.  
  BIND9 somewhere on this network. Configure elonn.com's primary name server on site  
  and use drizzle for secondary. Sound easy?  
    
\<P\>  
\<center\>

\<h2\>9/4/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
A mail server will have to wait for a little while.  
  BIND9 and Apache2 are also waiting to fit in.  
  The plan has changed from getting a job and having fun with my network to getting elonn.com out of the server closet and into   
the real world. If they won't give me a job, I'll make one.  
  As far as solutions:  
  Added a PIII 450 to the rack from a garage sale. Welcome stomp. Stomp will likely be the main web server.  
  Started the process of drafting a business plan.  
  Continued working on my CCNA cert. Anyone have a cisco router I could borrow?  
  Made a leash for Shredder. He does'nt really like it, but it sure is nice to be able to go out with him.  
  Added backup power to the tool box. 5K generator.  
  Did a massive cleaning of the shop.  
  Fixed the copier.  
  Had a nice weekend with some buds.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Continue study for CCNA.  
  Continue work on business plan.  
  Start to make stomp a web server.  
  That should just about fill up this week.  
    
\<P\>  
		  
\<h2\>9/11/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
O.K. Still looking for a job.  
  Aquired business plan software.  
  Put a hard drive in stomp and installed FreeBSD.  
  Snap now runs apache2 with php.  
  Migrated web server to snap.  
  Samba, local and network printers now work\!  
  Some NFS. The redhat box is still being difficult.  
  More CCNA.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
Continue study for CCNA.  
  Continue work on business plan.  
  Continue to make stomp a web server.  
  Stomp and snap will be mirrored failover servers using the RAID1 volume on scamp for data.  
  That should just about fill up this week.  
    
		  
\<h2\>9/18/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
MySQL on scamp. Accounts can access from snap.  
  The SAGE meeting was informative. Subject time management. A timely presentation.  
  As a result, I put a couple tools back into place.  
  Business plan is going slow as job hunting has taken priority.  
  ODBC for OpenOffice front end to MySQL. Wow, that was fun. I'm not sure this is ready for prime   
time.  
    
\<h3\>  
This Weeks Challenges  
\</h3\>  
I have to figure out how to disable swap delete/backspace before I go crazy or do some real damage.  
  Mostly find a job. Can't start a company with out some cash flow. Can't do anything if the   
bills   
are'nt paid.    
  

\<h2\>10/23/2002\</h2\>

\<h3\>  
Last Weeks Solutions  
\</h3\>  
O.K. Sorta monthly report?  
    
Job search yielded one interview at North Seattle Community College for a part time low or no pay job as Desktop Technician.  
    
Added GNU SVG apps to skill set.  
    
Added scanner to network.  
    
Upgraded scamp to RedHat 7.3.  
    
Had a devil of a time preserving the RAID volume. Turned out there was nothing to worry about. If one has a software RAID volume and does not format it during an install, one still has a software RAID volume. Very cool, but stated NOWHERE in the documentation.  
    
Samba printers on network. Added more NFS mounts so there is at least one common directory on each machine.  
    
Rewrote resume.  
    
Mark, Richie and Lonn did some more work on a-carpenter.com.  
    
Added three ip's to wan side for a total of four. Two for primary and secondary DNS. One for webservers and one for private LAN.  
    
Did a little hardware work for others.  

    
\<h3\>  
This Weeks Challenges  
\</h3\>  
DNS\!  
    
Build two nameservers (BIND9?) and zone files and register with whoever and take control of namespace.  
    
Keep looking for a better job.  
    
Gear up for Troll-a-ween.  
    
Work on an online portfolio.  
    
Use online portfolio to fill out the services section as an example of our product.  
    
That should do it for another week.  
  

\<p /\>

# 2003

10-30-03 living in chuck's basement.   

5/30/2003    
More samba and profiles    
\<p /\>  
8/18/2003  
Look into gkrellm.    
Tightening up the kiosk. Following Sam's list.  

8/18/2003  
Look into gkrellm.    
Tightening up the kiosk. Following Sam's list.    
5/30/2003    
More samba and profiles    
\<p /\>  
5/29/2003    
Samba and profiles  

\<p /\>  
5/23/2003    
more profiles    
\<p /\>  
5/22/2003    
profiles (see twiki)    
\<p /\>  
5/15/2003  
cadlab  

stack up 3 clients and see if everything works or not.    
\<p /\>  
5/9/2003    
A little more twiki    
cad lab license notes, etc.    
O.k. A lot of twiki    
\<p /\>  
5/8/2003  
Electronics Lab    
A little twiki    
more bind?    
\<p /\>

later in the eve:    
mess with menus    
add some "stye sheets?"    
\<p /\>  
5/2/2003    
more bind9    
\<p /\>  
4/30/2003  

drizzle is down?    
bind 9    
\<p /\>  
4/24/2003    
kerberos is installed and I think configured    
built and configuring bind      
\<p /\>  
4/18/2003    
Start cadlab rebuild over.    
This time start with a server install\<p\>  
\<p /\>

\<h2\>11/14/2003\</h2\>

\<h3\>WOW\! Been a while.\</h3\>

Reworking site.

\<h2\>11/30/2003\</h2\>  
Migrating stomp to upgrade box.    
Currently backing up user space.     
Put a ladder rack on Mazda.     
Figured out server side includes   
house sitting for Brad and Katherine last week.    
Instlled new fan in new stomp and put back in rack and started copying user data.     
\<h2\>12/2/2003\</h2\>  
Continuing to move data to the webserver from other boxes and the campus twiki.    
Tried to put a distributor in the Mazda.    
The mazda needs a name.  

\<h2\>Wednesday, 12/17/2003\</h2\>  
Bled mazda brakes. Big difference.    
Cut down tarp at crow's compound. Oh well.    
We need a better plan.    
Love birds are fine.    
Preparing for the feast.    
\<p\>  
Do this:\<p\>  
\<a href="http://www.w3.org/Style/Examples/007/maps.html"\>A cool menu for/from W3G\</a\>    
\<h2\>Saterday\</h2\>  
More preparing for the feast. Picked up Chuck's ice 7am this morning.    
Took one of those cool enclosed fire pits from Fred Meyer down to the space, hoping the fire marshal won't veto the longest fire on the year.    
\<h2\>Tuesday 12/23/2003\</h2\>  
Great feast\!    
Lots of good art, food and folks.    
Could not make it all night.    
Lars called, said there was still a little cleanup, so down we went. Dave and I and Chuck and some others. Finished up and then went and had a nice fire at the fire pit. Then some left over salmon and tortallini. Now hanging out with the birds.    
\<h2\>Wednesday 12/24/2003\</h2\>  
Spent the morning with Dave. Went to Fremont hall for Christmas eve and then the Phoenix club.    
A good way to spend Christmas eve.    
\<h2\>Christmas\</h2\>  
Morning with Dave. Short walk with Lizzie and her dogs. Coffee.    
Then Fremont with Eric. Then Artists in AA. Then home. Eric loaned me Office Space. Fun movie.  

\<h2\>Friday 12/26/2003\</h2\>  
Slept in. Not going to work.    
Going to work on the computers instead    
Today I want to get all data off of scamp and snap and swap thier cases.    
I'm starting to think I need my own space.  

\<h2\>sunday\</h2\>  
Slept in again.    
Making real progress on the data consolidation project.    
I don't want Bett to take the birds away.    
I am thinking that when I have a project like the data consolidation project going, I should work only on that project untill it is finished. One day at a time, one thing at a time.    
I don't know if I can do that.    
I think I should try.    
Not get distracted or spaced out or spread out like I usually do.    
\<h5\>I am going to try for a month or two.\</h5\>

# 2004

\<h3\>1/6/2004\</h3\>  
\<p\>  
Snow today    
Put monitor in rack.    
\</p\>

\<h3\>1/7/2004\</h3\>

\<a href="http://www.ubergeek.tv/"\>ubergeek\</a\>\<p\>  
\<p\>  
Assembled what will be shred late last night.    
    
fvwm    
    
fvwm on kiosk.    
??    
/\~/.wm\_style     
fvwm2     
??    
Got rid of title bar buttons, menus and "components."    
\</p\>

\<h3\>1/9/2004\</h3\>  
\<p\>  
Installed FreeBSD on what will be shred.    
Quick    
Then ports.    
Make server?    
/usr/ports/misc/     
make instant-server     
\</p\>

coffee.  

\<h3\>1/12/2004\</h3\>  
\<p\>  
At work. Thinking I need to clean up the documentation a little.    
A lot.    
\</p\>

\<p\>  
More Imaging Linux Boxen    
systemresquecd    
\</p\>

\<h3\>1/14/2004\</h3\>  
\<p\>  
shred\<p\>  
portsupgrade cuz courier didn't want to install.    
after pkg\_delete couier-imap-x.x.x     
\</p\>

\<h3\>1/14/2004\</h3\>

\<p\>  
Massive docs cleanup today.    
Absolutly no progress today. Dead stop on cloop trying to add scripts to the boot cd.    
Home now. I need a mail server.    
COFFEE\!\!    
\</p\>

\<p\>  
\<hr\>  
\<p\>  
The depresion is getting physical.    
I couldn't be whatever the hell it was you demanded I be,    
\</p\>

\<h3\>1/15/2004\</h3\>  
\<p\>  
Back to it.    
xmms for a while.    
\</p\>

\<h3\>1/18/2004\</h3\>  
\<p\>  
Paint bath.    
I could have sworn there was at least one square foot of drywall around here somewhere.    
    
Also messing with courier. Moved courier notes to elonn.com/dox/mail.html     
Installed apache port on new\_shred and renamed to stamp.     
Now to start apache and configure webmail. For testing as much as anything else now.     
    
Wow\! A great online book, \<a href="http://www.faqs.org/docs/securing/index.html"\>http://www.faqs.org/docs/securing/index.html\</a\>    
\</p\>

June 16th, 2004, signed on with tcm at unisys for 11.25 an hour.     
11-05-2004 bought milawaki drill motor while karin was out of town     
2-23-2004 abouts; spent a thousand dollars on paint, canvases and frames.     
I have the love birds.   

8-8-04 drove to medford for a job interview.   

\<h3\>1/20/2004\</h3\>  
\<p\>  
Trying to set up a printer on stamp.    
\</p\>  
\<h4\>Printing with FreeBSD\</h4\>  
\<h5\>Stamp \</h5\>  
\<p\>  
/etc/hosts.allow     
/etc/hosts.lpd     
/etc/printcap     
install /usr/ports/print/hpijs (ghostscript) port     
I give up\!\!\! Installed printer on scamp.  
\</p\>  
\<h5\>Scamp \</h5\>  
\<p\>  
/etc/cups/printers.conf     
/etc/cups/cupsd.conf     
\</p\>

\<h4\>1/27/2004\</h4\>  
\<p\>  
I am just so happy that daisy came back.     
That was really hard.     
\</p\>  
\<p\>  
\*\*\*\*\*     \*\*\*\*\*    
What does this do?    
for foo in \*.dist; do cp $foo \`basename $foo .dist\`; done     
\*\*\*\*\*     \*\*\*\*\*  

\</p\>

\<p\>  
perl: /usr/local/bin/use.perl port to use perl installed by the port.     
use.perl system to revert to original perl.     
\</p\>  
\<h5\>sed\</h5\>  
\<p\>  
:%s/\<\[^\>\]\*\>//g  	remove strings from file that start with a less than sign and end with a greater than sign (html tags)    
\<pre\>

:/^\<h3\>/s/$/\<\\/h3\>/g   

repeat previous substitution. count specifies the number of lines to  
    substitute on starting with address.  
    eg. :s/msdos/UNIX   substitute msdos with UNIX  
        :g/OS/&         redo substitutions on all lines with "OS"

\</pre\>  
\</p\>  
\<p\>  
for fname in $(find . \-name "\*" \-print)  
do  
sed '/word/s/word/new\_word/g' ${fname} \> ${fname}.new &&  
mv ${fname}.new ${fname}  
done  
\</p\>  
\<p\>  
http://www.opengroup.org/onlinepubs/007904975/utilities/sed.html     
\</p\>  
\<p\>  
lonnh@stomp/home/lonnh/public\_html/dox: sed '/  $/s/^/\<p\>/' mail-notes.html \> tempfile  
\</p\>  
\<p\>  
lonnh@stomp/home/lonnh/public\_html/dox: sed '/  $/s/  $/\<\\/p\>/' tempfile \> mail-notes.html  
\</p\>  
\<p\>  
\[root@scamp \~/test\]\# sed '/^\#/d;/\#$/d;/^$/d;G' test.txt\>test.no.comment     
test.txt     
\<pre\>

\# comment  
not comment  
line ends with \#  
\# comment  
not comment  
   
not comment  
\# comment  
\# comment  
\# comment  
   
   
   
\# comment  
line ends with \#  
not comment  
line ends with \#  
   
line ends with \#  
\# comment  
\# comment  
\# comment

\</pre\>

test.no.comment

\<pre\>  
not comment  
   
not comment  
   
not comment  
   
not comment

\</pre\>

\</p\>  
\<p\>  
aallix.com     
http://www.ateliervanlieshout.com/corporate3/index-b.html     
\</p\>

\<h3\>2/6/2004\</h3\>

\<p\>  
Have mail.  
\</p\>

\<h3\>ssl\</h3\>  
\<p\>  
Thinking about ssl. Where to put the root cert for elonn.com. On shred? With mail?     
And put ldap on scratch with sql? Maybe. Start there anyway.   
\</p\>  
Ah hem.  
\<h4\>Certification Authority\</h4\>  
\<p\>  
http://www.technoids.org/openssl.cnf.html  
\</p\>  
\<p\>  
freebsd: /etc/ssl     
fedora: /usr/share/ssl  
\</p\>  
\<h4\>ssl notes\</h4\>  
\<p\>  
A root cert for elonn.com.     
\</p\>

\<h1\>\*\*\*\* /ETC/SSL/OPENSSL.CNF IS SET basicConstraints=CA:TRUE SO IT WILL MAKE A ROOT CERT \*\*\*\*\</h1\>

A cert for each machine?     
\<p\>

\</p\>

\<h3\>2/19/2004\</h3\>  
\<p\>  
Getting ready for a yard sale.    
bought a bunch of paint yesterday. gonna make art. make money.     
\</p\>

\<h3\>painting\</h3\>  
\<p\>  
painting again. Bought 20 canvases and frames and a bunch of paint a couple weeks ago and now a dozen of them have some paint on them. And it is starting to come together, I think.   

\</p\>  
\<h2\>escape\</h2\>  
\<h3\>auctions\</h3\>  
\<p\>  
http://www.rbauction.com/member/login.jsp  

\</p\>

\<h3\>Week Ending May 2nd, 2004\</h3\>  
\<p\>  
This week ended with the three day Millionair Mind Seminar.     
I find myself reminded that I have the ability to succeed. I find myself ready to start.    
The seminar for me was a thorough review of basic, sound financial principals and attitudes. \<b  
r\>  
I have a fairly clear idea what I need to do now and what tools I need to put in place to do it  
.   

\</p\>

\<h3\>Week Ending May 9th, 2004\</h3\>  
\<p\>  
Really nailed down the code for teddi's site this week.     
One index.html file. Use an include directory off the root directory of the domain. Use a direc  
tory for each page. Symlink to index.html from there and use content.html files in each pagedir  
. \[domainname\].css, menu.html, etc go in the include dir.     
\<p\>  
Pushed dave's trailer project to clean basic frame and painted. I feel real good about the whol  
e project now and dave does too.     
We are going to Regina. Whoohoo\!  
\</p\>  
\<p\>  
This week I installed and began understanding gnucash. It looks a lot better than it did when I  
 checked it out a few years ago. I think I can run a business on this. Another Woohoo\!  
\</p\>  
\<p\>  
We, the escapes club, had our first meeting sunday. I think this could go somewhere.  
\</p\>  
\<p\>  
I have been doing my Millionair Mind exersises.  
\</p\>

\<h3\>Week Ending June 5th?, 2004\</h3\>  
\<p\>  
Working on the database.     
OpenOffice talks to MySQL. Next, get a webpage to enter data.     
Working on foundpet.us.     
\</p\>

\<h4\>2004-06-09\</h4\>  
\<p\>  
thinking about living mobile.     
Talked to Marissa about houseing the servers. Harry about the shop.     
Dave is talking to Nick about his mom's trailer. Plan/hope to go see it this weekend.     
Chuck sez he is going to sell the house and his anger causes me to be in a hurry to get out. I am eternally gratefull that he took me in. I cannot imagine where I would be now if he had not and I have done a piss poor job keeping my part of the bargain. It is difficult for me to continue to want to do anything for someone that only gets angry when I do.  
\</p\>

\<h4\>2004-06-15\</h4\>  
\<p\>  
Thinking that I should be/could be using all the systems I am considering offering. The email. The calendar. The contacts.     
Build a kiosk for internet browsing while I am editing kiosknotes. I commited to editing kiosknotes to my escape group.     
Also, get backed up. As a system that I also offer.     
\</p\>  
\<p\>  
It should be pretty easy to enter all the financial data for this year. Just the bills, income and business expenses. The rest is just "misc" expenses. Or "daily."   

\<h4\>2004-06-16\</h4\>  
\<p\>  
I have a job.     
With Unisys as a field tech. Not a lot of money and not "full time" but a jobl.     
\</p\>

\<h4\>2004-06-22\</h4\>  
Got shredder to come down today.     
\<h4\>2004-06-17\</h4\>  
\<p\>  
I started my new job today. Dell certified laptop, desktop and server in a few hours instead of a couple days. Good start.     
\</p\>

\<h4\>2004-06-28\</h4\>  
\<p\>  
Good day. Started late, did most of the stuff on lists and took kid to ballard. Thought about keeping it simple. Thought, I should  
be making money, doing paperwork, running necessary errands, eating or sleeping. Very few exceptions. Always acceptable to help someone else?  
\</p\>

\<h4\>2004-06-29\</h4\>  
\<p\>  
I spent all my money without a thought for the future and now I don't know how I am going to buy gas to do my job. What the fuck is up with that?     
When am going to learn what?     
The check I wrote chuck for power bounced. Oddly, it posted several days later than the funds were "debited" from my account. that is, the check showed up on the 26th as a debit on the 22nd. Hmmm... And now I can't log into my account. I'm done with washington mutual.     
I am done with web hosting. It is time to face facts. I make money creating websites. I lose money hosting. A lot of money.     
How do I move these accounts off my servers?      
\</p\>

\<h4\>2004-07-01\</h4\>  
\<p\>  
I HAVE TO GET RID OF A BUNCH OF CRAP\!\!     
How?     
Also, I need a real budget. In a spreadsheet.     
\</p\>  
\<h4\>2004-12-31\</h4\>  
\<p\>  
\</p\>  
\<p\>  
Coming into the new year.  
Wow. Have not been here for a while.    
Where to begin?     
Well, Karin died. I live in the old Northgate house with all the birds. My job is not making a lot of money.     
I am paying too much for rent. Don't really know how I am going to handle bills this month.     
I think the birds are doing well. I gave them the whole front room. I have more to do with lighting and such. I want to give them a fountain.     
Dave scored me a chevy van I can't afford to transfer the title for.     
I got a bluetooth phone and headset on ebay and an ipaq from George so I am totally techno at this point.     
I have an awfull lot to do and am trying to do it in order. It is time to catch up with taxes.     
And decide whether or not to go bankrupt.     
\</p\>

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
\<h2\>2005\</h2\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

\<h4\>2005-1-1\</h4\>  
\<p\>  
Bills.     
Drove down to Georgetown and had lunch with Dave. Took a quick look at the van.     
Thinking about moving the servers. Need to make a plan.   

\</p\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
\<h2\>2006\</h2\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

2006-03-10  
\<p\>03/10/2006 \</p\>  
                                                                                  
took the day off and did quite a bit of nothing.     
made progress on cleaning the shop. got a walkway around all the debris and made a pile that is leaving.     
towed the trailer around a little. went well.     
watched a movie with the birds.     
time and expenses.     
printed some stuff for the meeting tomaro.     
started on clearing out the paper archives.     
that's hard. living life over. seeing my state of mind at the time. the damage.  
the loss. the lost.     
hard to decide what to throw away.     
i love my birds.     
\<p\>\</p\>  
i know things are much better now than they were not so long ago. I know that. Something still hurts most of the time. I cannot imagine being truly happy again, if I ever was. I have some hope. try to have some faith.     
\<p\>\</p\>  
I can tell that I am afraid to speak out. I can see that we all seem to be. I have noticed that the bumper stickers are gone.     
Even Pam asked at ihop, when is it time to leave?     
When is it time to get out?   

\<h4\>2006-03-26\</h4\>  
Thinking about geographic independance and birds.     
\<h4\>2006-1-18\</h4\>  
I forgot this page was here.  
Sunday, day off.     
Did nothing.     
washed car, freed the two mice that lived through being in the bucket for three days. I don't know how two died.     
Went to the video store. watched "good night and good luck."     
put antique wharehouse secretary desk in car. See how that works out.     
installed mozilla thunderbird.     
\<p\>  
last night messed with marissa's computer some more, Attached zip drive after backing up data drive to backup drive. and some cleanup. and dinner with dave and cid. toy party in bellevue to start the day. bunch of new toys for the kids.   

2006-05-09  
\<h4\> Tue May  9 22:31:48 PDT 2006 \</h4\>  
\-d does that.     
regular work day. 8 calls. 4 at sysco.     
played with birds.      
Harry came over. Looked at his laptop.     
Ate pizza.     
Harry took the trailer away,      
going to bellingham tomaro. esf.     
Mikes mash yesterday and the day before and at least a day before that.   

2006-05-17  
\<h4\> Wed May 17 23:55:55 PDT 2006 \</h4\>  
1\. Clean shop  
2\. Play with birds  
3\. accounts this morning  
4\. good work day  
5\. might have accepted painting for now

Made some progress cleaning the shop.      
Had a good time with the birds making dinner.      
Started Narnia.      
I think I've had about enough of the sadness and panic about not being able to afford to live anywhere near where I think I want to live.      
I'm thinking (today) that I might just hang out here for a while and go my job and paint.     
It is warm enough to paint in the shop.   

2006-05-18  
\<h4\> Thu May 18 20:21:07 PDT 2006 \</h4\>  
Wow, I am really obsessing on camping gear and getting rid of stuff.     
Looks like I am going to Richland again tomaro. Enough mileage to pay for a tent maybe.   

october.     
2006-10-20 \<p\>  
paperwork email for elite at unisys   

some dental work     
painted the pissed off patriot and debuted sept 30th   

november     
flyday, clean bird room     
van front end     
phenomenauts     
some snow     
saw the butoh thing with cyd.     
lined up a show. couple pieces in pauls gallery     
seacompression     
shredder started being bad at fly day   

december \<p\>  
 TAC    
7,10,11,12  
close a bank account and join the credit union in shoreline     
12/23 hot tub with the girls   

\<h4\> Sun Dec 24 18:09:57 PST 2006 \</h4\>  
start a criteria list for siting the escape pod     
no poultry farms within 300 miles.   

closet unit first?     
\<p\>  
somewhere to hang clothes inside   

\<p\>  
about the shower. I use a lot of hot water when I take a shower. Can I use a lot less? Sure. The problem is time standing in the shower stall wet and cold. The solution? Small room and a fast heater. Take a shower IN the sauna.  
\</p\>

\<p\>  
Niel Stephenson  
xwmconfig X window manager config   

\<p\>  
xdpyinfo shows a bunch of stuff about X     
numlockx     
./configure, etc     
add numlockx to begining of \~/.xinitrc   

end of december joined the fedora lounge

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
\<h2\>2007\</h2\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

\<h3\>2007-12-05\</h3\>

went to dinner with jesse and his partner, ben and diana, our russian trainer, alec at the dog and pony in renton.     
happened into donna from unisys. she informed me brewster went in for bypass surgery today. i think i'll give him a call. and george.     
taking a few notes using my account at red lion after meeting with dave in georgetown to celebrate his sale of the stiletto to doug lemay.     
enough for now, need sleep.   

\<h3\>2007-12-09\</h3\>  
2-11-2007 bought a-2   

2007-12-26

find all this stuff and put it in one place.  
how many times have I said that?  
The problem:  
where?

as far as art goes, I have started to think that I like this dandy stuff and the nomadic.  
I propose there is no more nomadic an artwork than the conveyance itself.  
The art car. Or ArtVee as the case may be.

the dandy, the flaveur.

i am studying this stuff and walking around and looking and thinking but there is no real evidence that I am ever really going to record any of this in earnest. No photography, not journalistic anyway. more random and incomplete than anything.  
Same with the painting. painting is a pain in the ass. i love doing it, but it ties up a lot of space i do not have and then continues to tie up space with the "finished" work. The perpetual need for more space for the flat stuff. Fuck, what a headache transporting and storing paintings has been my entire life\!

On to the artvee. sketches in sketchbooks and into the actual piece. I live in the actual piece and am part of it. what I wear and where I go. Who I talk to and what I talk about is all part of the art.  
me, my birds and my truck.

doomed to lead in a culture that doesn't care

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
\<h2\>2008\</h2\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
2008-1-8  
furnace issues again this morning.  
woke up at 6:45 to the fan blowing cold air. again.  
drove to dave's and connected to shore power and put the oil radiator heater in and drove the mustang to work.  
got to work too early.

I am so done with the pacific northwest in the winter.

notes right here when i'm not able to connect to the network. «br»

Woodstock  
Hair

2008-1-9  
I have a blog.  
what the fuck am I going to do with a blog?  
something interesting enough to generate enough traffic to make some money?

been parked at dave's. furnace seems to be working fine.

done  
2008-1-12

logging into web server today, noticed this.  
\<pre\>

Lonns-Macbook:\~/$ ssh lonnh@elonn.com  
lonnh@elonn.com's password:   
Warning: No xauth data; using fake authentication data for X11 forwarding.  
Last login: Thu Jan 10 11:54:27 2008 from 64.122.121.114  
Copyright (c) 1980, 1983, 1986, 1988, 1990, 1991, 1993, 1994  
	The Regents of the University of California.  All rights reserved.  
FreeBSD 4.6-RELEASE (GENERIC) \#0: Tue Jun 11 06:14:12 GMT 2002

Welcome to FreeBSD\!

Before seeking technical support, please use the following resources:

o  Security advisories and updated errata information for all releases are  
   at http://www.FreeBSD.org/releases/ \- always consult the ERRATA section  
   for your release first as it's updated frequently.

o  The Handbook and FAQ documents are at http://www.FreeBSD.org/ and,  
   along with the mailing lists, can be searched by going to  
   http://www.FreeBSD.org/search/.  If the doc distribution has  
   been installed, they're also available formatted in /usr/share/doc.

If you still have a question or problem, please take the output of  
\`uname \-a', along with any relevant error messages, and email it  
as a question to the questions@FreeBSD.org mailing list.  If you are  
unfamiliar with FreeBSD's directory layout, please refer to the hier(7)  
man page.  If you are not familiar with man pages, type \`man man'.

You may also use /stand/sysinstall to re-enter the installation and  
configuration utility.  Edit /etc/motd to change this login announcement.

You have new mail.  
/etc/make.conf contains overrides to /etc/defaults/make.conf, which  
controls the options used to compile software on this system.  
lonnh@stomp/home/lonnh:   
\</pre\>

I have a web server. I have had a webserver for a long time. I need to ensure that I always have a web server.  
This is where it all goes.

All the inhouse twiki stuff, all the google documents stuff; the note and document.txt files spread all over hell and gone, all go right here. this is the only place that has always been there, no matter where there was.

\<h2\>To Do\</h2\>  
sell the damn mustang.     
PAY the cards   

\<h2\>2008-1-30\</h2\>  
It's time to tell the story.  
I live in a motor home. It is a bit of a dream come true, the hard way. I had planned/hoped to live mobile since I was quite young. James West and the Who. Hippies that came to visit. Really cool house trucks.  
    
Freedom.     
Now I live in a motor home. A camper. An RV.     
I am a member of the Escapee's Club graduating class of 2007\.  
    
I went full time in June, maybe july of 2007\. I went despite the fact I was not ready. I went anyway. I knew that I would never go if I waited untill I was readdy. So I went. In a chevy van. With a parrot.     
I learned how to park under the radar. How to park level. In the alleys. With the door facing a shadow. In the trees. Away from their eyes. I learned how to shower in the fitness center at work. I ate out too much. I pissed in a jar and learned where to empty it. \<p\>  
I did this for four months or so, untill I bought/financed a 23' Four Winds class C. Now I live in that with 2 parrots, Daisy still and Boo, who I did not realize was my buddy until he moved back in. He was always Karin's bird.     
Shredder, my boy, the Green Wing Macaw that I love lives with Jackie now. He loves Jackie and wants to kill me when she is around. And Jackie has always loved him. More on Jackie later. Cali lives with Margo. We did not know Margo liked birds, really. Now they are inseperable. Go figure. \<p\>  
Now I live in an RV. A camper. A truck. I park where I want to. Level. I step out into the public and say "good afternoon" and such. I make living in an RV look good. I look good.     
I found the fedora lounge while looking for a red hat. I wanted a red hat because I fancied myself a bit of a linux geek. I found the fedora lounge and now I wear vintage suits, starched shirts and nice ties. The details are important. And particularly the hats. I have many hats. And I talk shoes with my co workers. The more I do this (dress well) the more I want to. The more I like what it makes me feel like. The more I like how I am treated.     
Best, I like the way I want to treat others.     
I have inspired others to dress well. My friend and fellow linux geed at work now has two fine fedora. Actuall a fedora and a homburg.     
Craig has started wearing his fedora to work. And is pleased as punch to have inherited a fine straw boater. A damn fine straw boater. My buddy Bob makes an old fedora I gave him look fine. And his old friend Henry, my new pal around town has taken to sartorial finess with gusto, yeah addiction. An addiction I share and feel do shame for.\<p\>  
I speak a little of work. Co workers. It has not always been that way. \<p\>  
I have a great job. I am the seattle office of parallels virtuozzo tech support team lead. How this happened is not entirely clear.     
I had given up on a tech career. I figured I must have been wrong about my ability, fitness, appropriateness, whatever. I had tried and failed, I thought. Abouth the time I gave up and decided to go full time. Go to burningman and not come back untill spring. Make a living selling vintage clothes on ebay. About exactly that day I got a call from volt. A company I had interviewed with a few months prior wanted to know if I was still available. Of course, I was. And here I am. Did not go to burningman again. Am not where it is warm. Do not live in a crappy old chevy van. Don't really have time to sell vintage clothes on ebay.     
And I'm O.K. with that. \<p\>  
Somehow, something like that has become a bit of a mantra lately. "This and that and I'm O.K. with that." Or, "this would really suck if I didn't love it."     
What's up with that?     
\<p\>  
I am coming to realize how not in charge I am. Not even with what I do. It is not so much up to me as it is up to the god that I don't give a fuck what you think I mean when I say it anymore. Or something like that that it really does not matter ....     
I live in an RV. I am a member of the escapees club graduating class of 2007\.     
I am returning from st paul minnisota. work. watching alec configure virtuozzo and sql. learning what i will need to know in short order.     
They expect me to understand this product and I probably will.     
I start each section with "I." A better writer, a writer with style, would bring an engaging start, a reason for you to listen.     
\<p\>  
There is a Habadasher in St. Paul. There is nothing like it where I live. I told them as much and begged them to open a shop in Seattle. She said she would not allow her son to move that far away.  
    
The Habadasher, Heimie's, can be reached from the street only though the skyway gets one quite close. The Skyway in St. Paul claims their skyway is the largest in tha world. Navigating it was like exploring the city from the inside.     
My first evening of exploration my first advemture in the city led me to Micky's diner. Micky's diner is hands down the most diner like joint I have ever dined in. It's the real thing, kids. It has been in all the movies and everyone has eaten there at one time or another. Sixty five years in the same place. Open all day, everyday. A place of gossip and fame to be sure.     
We got "best in show" at mac world. Again. I got to feel like a rock star at mac world. "I'm with parallels. We got best in show, again."     
I'm O.K. with that.     
Sometimes, the music is hard. There is no story if there is no one to tell it to is a line in a current song on the radio.     
More about Karin from time to time. More about what a mess that was, should never have been, is no longer and what that may or may not mean anymore.     
My Dad died last year. Not real sure what that means, really. What a fucked up relationship that was. It got better, I think, and then ceased to matter? as he lost his mind. I remember thinking for the first couple of years that he was faking it. At least exagerating. Just the kind of thing he would do and he may have. But reality took over eventually and losing his mind became real. I never really got to ... \<p\>  
The story. \<p\>  
I was with Karin for 20 years about. Roughly. Off and on at first. Roughly at last. Shortly after I gave up for the last time, she was diagnosed with lung cancer. It seemed like a good idea to move back in, "to help take care of the birds."     
I think I will thank god that I did not have to take care of a terminally ill bitch for 2 years.     
Can I laugh about that today? Yes. But oddly, it still hurts every time. Go figure.     
My typing ability is at the point, after 25 plus years where I can actually write this way. I believe I will.     
I love my birds.     
:

\<h2\>2008-1-18\</h2\>  
I might be late on another payment somewhere.     
We are parallels and we are at mac world and we got best in show. How do you think my day is going?     
For fuck sake, I waited a long time for this and I LIKE IT\!     
An attendee was the first to let me know we had hit the ground with a new build. I called Craig and he said we had a new build and it fixed drag and drop on tiger. And I have a server 2003 license. And that Bill said I was doing a "great job."     
It hasn't been this good in a long, long time.     
It is today\!     
My feet hurt, I'm exhausted, and I'm O.K. with that. \<p\>

2008-12-06  
a necessary addition of folly.

2008-02-01  
How dare you?  
How dare you tell me my minimum payment is x when x is KNOWN BY YOU to be insufficient to prevent an over limit fee\!?\!  
How dare you\!?\!  
Many years ago, I had an account at the local bank. A bank with a fireplace I sat around with my banker from time to time. My banker knew my name.  
That was a Washington Mutual Bank.  
You are not a Washinghton Mutual Bank.  
You are an affront to your own dignity.  
You use every method you can devise to squeeze every dime yoiu can steal from me.  
I will pay off your offensive card and run from you.  
You work for this company. You know what this company does and you do it too.  
How dare you?  
lonn

2008-02-23  
\<p\>  
reading the escpees forum     
"why fulltime"     
For the simplicity and the freedom.     
I was pretty sure the Dali Lama, Rockafeller and Jesus knew what they were talking about when they among all the others said simplify, get rid of your stuff.     
I was pretty sure it was something I was not going to be able to understand untill I had seen it.     
It was true. And now I am beginning to understand it.     
I still have a little stuff. A tool truck. A tool van. I was planning on getting a trailer to put all the tools in the van in and tow behind the rig.     
I am beginning to understand it. I no longer want to tow a trailer full of tools and crap behind the rig.     
Not simple enough.     
Keep it simple, really simple.   

2008-04-20  
I've been going thru the boxes of old paper that are taking up all the space in my motor home while camping ant Lake Sawyer.     
This is really hard. A lot of stuff about Karin and Sue and fucking up and never, ever having enough money.   

"the effects of which penetrate everything I am going to do"     
lonnatic

2008-07-29  
considering aborting burningman again this year. I can't really afford it. no one I know is going besides jim simmons.

I wrote this July 29th. It happened while I was in St. Paul with Alec.  
In the process of writing a script for a client installation, a colleague required a variable name neither of us could remember. We were so firewalled on this site we could search with Google yet could not follow any of the links returned. I discovered that I could secure shell off of the site so I logged into a server I had online from a terminal on my macbook and using a text based browser on my box at home, quickly found the needed variable name on the internet and relayed it to my colleague saving the day\!

Over 20 years working in customer-facing support and service roles combined with my technical agility have prepared me to succeed in this role through leveraging my expertise and compelling personality.

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\* start lonnatic \*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
I pulled this section off blogger 11-19-2008 2008-11-19  
            
I am Lonn Hagerty, just lonn will do. I am a geek with a fine art degree living with two parrots in a motor home. Living a dream.

        

      

        
First BLM stay  
While researching Josha Tree I found a map on the national park service website describing BLM land to be used instead of overflow camping. I am parked in the area north of highway 62\. I am on top of the world, surrounded by city lights below camping by myself in the middle of a large flat area frequented by motor-cross riders, radio controlled airplane pilots and target shooters. I might sit here and think for a couple three days and do a little painting on the rig.

And Ventuura  
Santa Barbara is very RV friendly. Right now it is also on fire.

Strolled State Street in Santa Barbara at night and again during the day. Walked over to the beach both times but did not really hang out there. Same in Ventura. Strolled a little and rode my bike in a grid all over town end to end. Found a good hole in the wall burrito but did not hang out on the beach. I guess I just don't have what it takes to be a beach bum. I think I have had enough beach. I want the streets and art and food and coffee. And I want desert and mountains and lakes. The beach is salt water, sand and attitude and I have had enough of all of that. Don't get me wrong, the people I have nodded to, talked to and bought stuff from have all been real nice all the way down the coast from south of San Francisco through Monterey, Big Sur (even though I basically drove right through it), Santa Barbara and now Ventura. Once I got past San Francisco where too many people seemed to be competing for too little of something, I know not what but they can have it.

So enough beach and coast. The work I thought I had in LA fell through so I think I'll head to Joshua Tree now. Borrego Springs, Slab City and Quartzsite.

Oh, Birds of Paradise are blooming here in parking lots and along the side of the road.

Santa Barbara  
Woke up in the rest area on 101 just above Santa Barbara near Gaviota pass. I drove there in the dark. I want to stop driving in the dark. I miss good stuff. As I came over the last ridge into view of the ocean, the first thing I noticed was oil rigs. I did not know there were oil rigs in the Santa Barbara channel. I did not know it was called the Santa Barbara channel. Then stopped at a nice "Vista Point" and watched seals and pelicans fishing together.

So far the Eee is an amazing machine. With my Novatel usb727 from the 3G Store and a usb extension cable, I have been online without power worries since I bought the Eee Friday.

It looks like I don't have anything to do for a week and then two or three weeks light work in Los Angels, San Diego and Joshua Tree or a couple weeks in Los Angeles and Joshua Tree then into Arizona. A couple hours in the morning then the rest of the day to explore the area, do it every weekday then explore the whole weekend. Finish the first two weeks just south of Joshua Tree. Then...?

Big Sur at night  
I don't know whats wrong with me. I drove all the way through Big Sur in the dark. I guess I only need so much California coast in one trip. I went to Point Lobos State Reserve which is really nice but it started raining and after a while I was soaked through, exactly the thing I left Seattle to get away from. So I cut the stay short and went to see the Bixby bridge. I think I drove over it in the blinding fog and driving rain. I never saw it or even know when I drove over it. I thought about stopping for the night several times but the wind was so strong it drove the fog like penatrating rain and I had no internet coverage and wanted to get some work done. (play with the new   
Eee) So I drove through in the dark. Now I am in Morro Bay, in an Albertson's parking lot. I was just going to get some breakfast  groceries and look up someplace to stay but there were a couple rv's parked here already, slides out and levelers down, I decided to crash right here tonight and figure out what's next tomarrow.

I like the Eee. I like not having to worry about power anymore. That was making me crazy. I like everything about it. I will never get used to the keyboard but I can just plug in a full size mouse and keyboard once I am landed somewhere. Later I'll probably get a big screen for it too. But it fits in my small Filson shoulder bag and uses hardly any power. I don't need to worry about being online too long and running the truck just to charge the batteries for the computer anymore.

Pure joy\!

I'll try to give some more details about the box but there are already some thourough reviews out there. I got the brain dead 4 gig Asus Eee PC 900A. No camera, no bluetooth, $300 out the door. So much computer for so little money. Astonishing\!

Back to Monterey  
We spent the weekend in the Thousand Trails park between Morgan Hill and Gilroy. Got the batteries all charged up, took three "hollywood showers," washed the rig inside and out, spent way too much lazy time surfing the web and did laundry and ironing. Also worked on the new bicycle a little. It rained like hell all day saterday so that kinda cut down on real stuff hence the lazy time on the web. I learned a little bit about something I think and got caught up on the Fedora Lounge and Escapee's forums.

Now we are back in civilization working on checkout stands. POSs we call them, Point Of Sale not, well, what we would rather call them most times.

Got the new bike some pedals and a cable lock, adjusted everything and discovered the main grip shifter is broke. No wonder it shifts funny. Need a new one, will probably glue this one. This bike is just to hold me over until I can save up enough for a real, new bike.

And, picking up an Asus PC 900 Eee friday, probably new from Best Buy. Maybe I'll write a review.

It's raining in Watsonville but only for today they say. I think we'll hang out in Monterey and go to the Aquarium this week and try to hit the Boardwalk in Santa Cruz this weekend.

The Path Here  
At every turn the Universe has made several stones available to choose as a path and each time there has been a stone in this direction.

We do have choices and we do make them but how they all fit together is far too complex for me or any single person I know to understand. Everything is for everyone; you are here for me at this moment, the advertisement on the passing bus is for me and for the person that sees it in the next moment. How it effects me is shaped by every other thing in my experience right now and the same for the next person.

I am slowly working my way south by making choices of which work I chase. I choose work within current range in the southern part of the radius.

Often times I make choices within range or that I believe I are actually possible or I am capable of, avoiding what I fear and that which I feel incapable of in the general direction indicated by erroneous opinions based on incomplete and false information and assumptions.

Also, the shortest distance between two points is often trespassing.

Base Jumping Raven  
Yosemite National Park was the first land set aside to be protected in the United States as the Yosemite Grant. Originally, Abraham Lincoln signed the first park bill in 1864 setting aside Yosemite Valley and Mariposa Grove. Mariposa Grove is where Galen Clark, a conservationist who had been diagnosed with consumption and given 6 months to live, went "to take my chances of dying or growing better, which I thought were about even." He spent the rest of his life there educating people on the wonder of the Sequoias and lobbying successfully for their protection. He died at 96 years old. 

Two years later the Yosemite Valley and Mariposa Grove became a State Park and in 1890 the area surrounding the State Park became a National Park. In 1903 while camping near Galcier Point together, John Muir convinced Theadore Roosevelt to unify all three areas into one National Park which he did in 1906 creating the Yosemite National Park we know today.

I hiked up to the Museum in Mariposa Grove looking at trees and birds and squirrels and chipmunks, listening to birds of all sorts, smelling the burnt land left by "managed fires" that had been set recently along the trail and other smells I remember of California from when I was there as a child. It's not much of a Museum but a fine destination none the less. It is a small, long cabin with a porch running the full length of the front with three steps also running the full length of the porch. A large black bird was trying to get up the courage to climb these steps to get to a back pack left unattended and open a little too near a couple entirely involved in attempting to fashion some sort of child carrier on the man out of an enormous scarf. This bird eventually gave up and went about other business. Later, near the trailhead chatting with a Tram driver giving her passengers a stretch, the conversation turned naturally to birds and she informed me these large black birds were Common Ravens. She also related that she had befriended one up by the Museum that had a penchant for backpacks. I told her I knew her bird.

Glacier Point, where Teddy and John Muir camped, is where one goes for the spectacular view that is the attraction to Yosemite National Park. According to one of the many informative plaques displaying historical information, trivia, maps and descriptions of features Glacier Point is some 3200 feet above the floor of the Yosemite Valley and overlooks fully one quarter of the park. One such placard presents "Overhanging Rock" at 7200 feet, presumably above sea level. Overhanging Rock is the quintessential rock in every other episode of The Road Runner inevitably bringing about yet another demise of Wile E. Coyote. I had been aware, audibly, of a a Raven in the vicinity. Ravens have a peculiar call I will not attempt to describe here. A short time later, this Raven landed on Overhanging Rock where he raucously announced his presence until he had gathered an audience of a dozen or so tourists and photographers whence he calmly and deliberately stepped off the edge. Nose first, wings folded, out of sight. I don't know if he was inviting us to join him or saying "hey, watch this" but I had definitely seen a base jumping Raven.

Going to Yosemite  
I was offered some work spread all over California so I put together a route that gives me almost a week off, puts me in the SKP park in Coursegold, California about thirty miles south of Yosemite and takes me back to Santa Rosa area for a week and a half and then dumps me in Salinas, striking distance from Arizona.

So we are going to Yosemite.

Nice place, Santa Rosa  
Work dragged me from Fremont California up through the central valley and into Santa Rosa. I am in a Walmart parking lot south of Santa Rosa in Rohnert Park, a planned city modeled after Levittown in New York, the first "mass produced suburb." Levittown was built between 1947 and 1951, Rohnert Park began building in 1957 and was incorporated in 1962 as a city separated from its original township, Cotati, which incorporated the following year and is one of two american cities based on the hexagon.

Fremont California in no way resembles my old, beloved Freemont Washington nor the civalized mundaneity Fremont Washington has become. The central valley appears to be a sweltering hell hole pock marked with "Gateway Malls" and thousands of square metric miles of ticky tacky they don't even bother to paint different colors where there must be some rule that if the vehicle is moving the throttle valve must be in the fully open position. Some kind of advanced Californian fuel economy strategy. The North Bay is much nicer both aesthetically and personally so far.

I think this part of california is more difficult to park in than Seattle or Oregon. But it is working so far and experience has shown that it just gets easier as I become more familiar with the landscape.

Santa Rosa is surounded by groovy little towns like Sebastapol and Petaluma with Arts Councils, old, old architecture, vintage shops, bicycle shops and coffee houses. I might hang out here for a while.

Art Car Fest  
Oh, Art Car Fest was a blast\!

"How Berkley Can You Be" is just a good ol' hippy gathering that makes me nostalgic for my childhood and the really good art cars are always inspirational.

Harrod Blank's new film, Automorphosis, is fun and truly inspirational as well. If it becomes available for you to see, you must.

My art car (artvee) the HMS Escape is nowhere near ready for prime time so I did not try to get in the parade or any of that. Just there to support and enjoy again. It seems the work putting the lifestyle together is just as important to me as the actual paint and structure. The simplicity, freedom and all that. But simplicity and freedom should mean I have plenty of time to work on the Escape so we shall see.

Going to California  
Finished the work I found in Oregon and it is raining.  
Gotta go.  
Off to California. Have some work in the San Fransisco Bay area next week and this weekend is Art Car Fest. Should be fun.

Full Time  
I am member 99048 of the Escapee's RV Club graduating class 2007\.  
Graduating class means that is the year I went Full Time.

What does it take:  
Every time I find something written about full timing in an RV, there is a section titled something like "what does it take," or "are you made for the full time lifestyle?" And there will be a list of qualities one needs or does not need like adventurous, curious, boring, etc. One person's writing I enjoy suggested that if you answer the question "are you happy where you are" with yes, then you are probably not made for the full time life and I have a differing view. Sure, if one has a burning desire for change that will help as they move about the country side, wandering yet not lost, not planting roots for a while if ever again at all, but I suggest it is also important to have been satisfied with what one had and where one was. This brings to mind an anecdote I heard long ago that has stuck with me to this day and goes like this: (my version)

An old man was sitting on his porch watching his neighbors pass when along came a stranger and inquired, "I just moved into town. What are people like here?"

The old timer asked "well, what are folks like where you're from?"

The newcomer replied "not so nice, quite mean and self-absorbed really."

"That's pretty much what you'll find here." the old man reported.

Shortly, another stranger approached and asked the same question. The man from his porch posed his earlier query and this stranger replied, "Folks back home are great, the best people on earth. I'm really going to miss them. Out-going and fair and would never let a friend down or a stranger go hungry."

"That's pretty much what you will find here, neighbor. Come on up here and set a spell. I'll introduce you to a few."

There are many versions of this tale and not a single one true either I'll bet. But I believe the point is rock solid truth anywhere with anyone. And terribly important to anyone considering going full time in an RV.

simplicity  
"Simplicity, simplicity, simplicity\! I say, let your affairs be as two or three, and not a hundred or a thousand . . . keep your accounts on your thumb-nail. . . . Simplify, simplify. Instead of three meals a day, if it be necessary eat but one."

Henry David Thoreau (Where I Lived and What I Lived For)

We have been admonished all along by the likes of Ghandi and Jesus, Thereau and Ram Dass. Get rid of your stuff; physical mental and emotional, and keep it simple. Here, now. At some point in my life this started looking like good advice I did not fully understand. How could I think I truly understood these ideas, embraced these ideas and still have all this stuff? A kitchen with many, many drawers full of stuff. I knew pretty much where everything in that room was. A "to do" list that scrolled onto the next page\!  Literally tons of stuff in a shop that required more tons of stuff outside in materials racks and sheds. Bedroom closets, bathroom closets, night stands, good god how far can this go on? A pile of plans I routinely admitted just were not going to get done. Glove boxes in three cars. How can someone with all this stuff claim to have even a glimmer of a clue what Thereau is talking about? Honesty eventually took over and I admitted this all looked like good advice, I sincerely believed these people were telling me the truth, but I just wasn't getting it.

I developed the idea that this, as I liked to describe burningman, was "something impossible to describe from the inside and impossible to understand from the outside." I had heard things like "one cannot think their way to a better way of living, one can only live their way to a better way of thinking" and, one of my favorites, a quote from Ray Bradbury: "You’ve got to walk up to the edge of the cliff, jump off, and build your wings on the way down." I had to live it before I could think it. How?

I have dreamed of living on the road, free, "mobile" as The Who put it, since early life. It seems to be a normal, common dream among people. We were nomadic originally. Perhaps it is genetic, primal, whatever. A friend had said, "if you want to get rid of a bunch of stuff, move onto a boat." It was a jest but the truth was unmistakable. The challenge for me with a boat is it is difficult to step out of a boat into a grocery store. Perhaps a motor home?

So I moved into a motor home. And now I think I get it.  
And the Adventure Begins  
August 30th 2008 began much like many other days; with no sense of urgency nor even   purpose. This is the day that the Good Orderly Design of the universe allowed me to depart on my new adventure. I am running from the rain. I have packed up and headed south. I may not have everything I need. I may have some things I will not need. Enough thinking and preparing is enough. I cannot abide my life slipping away in the service of something I do not enjoy or even care about. I refuse to fail to live.  
I honestly think this is what I am "supposed" to do. The universe has put just enough, not too much, in place for me to ignore. As an example, some time ago I was standing in the local thrift store when a worker there set a musicians equipment case on the floor right in front of me. I know what these cases go for on the open market so I was surprised and pleased to note this one had an impossibly low price on it. I thought "this in mine", picked it up and took it "home." As part of my final details to leave, I listed it on Craig's list, hoping to make it one less thing I would leave in the trailer at Dave's. I had resigned myself to the apparent fact that I would need to endure another week or so of rain while waiting for another UI deposit when a young man called, clear as could be on the value of the case and eager to close a cash deal on it. There was my fuel enough to get free of the rain.

I hoped to be clear of the rain in Portland so I pulled off the freeway there and followed the signs to city center and the general direction of Martin Luther King Junior Street or Way or whatever until I found a good place to park next to another freeway behind a Pepsi Cola bottling plant. And took a walk for the first time as a real boon docker. An escapee.

Every city has a Martin Luther King Junior something or other named street and it is always in the most interesting part of town. I found the vintage shops, the coffee houses with the freshest art in the city poorly hung and badly lit. And tattoo parlors, bicycle and skate shops and an ad hoc skate park under a bridge among the places the "homeless" camp. I am "homeless."

Portland however, was not where I was to stay for any time. Marcus had commented that people from Washington drive through Portland. No difference to appreciate. The ensuing rain proved this true in my case at least. Onward.

The next rest area south of Portland Oregon is a beautiful heavily wooded and spacious park of a rest area. This was to be my first stay in an Oregon rest area so I was interested in what the rules governing usage of Oregon Department of Transportation rest areas might be. I found that among others, the rule of most interest to my situation was not stay more than 12 of any 24 hours. More lenient than Washington State which asks "please limit your stay to 8 hours." Although Washington's rule has never been enforced on me. I learned while chatting with a gentleman I met strolling the grounds that several of the other motor homes on site at the time lived there. Oregon apparently enforces their rest area rules as stringently as Washington. At one time this rest area had an RV dump station but it had been filled in for some reason. Monday morning I had been traveling for a couple days and taken as many showers and it was time to pick up water and dump tanks. While writing a bit, having breakfast and strolling the grounds some more a neighbor packed up his rig leaving his dolly and car behind and drove off. On his return I approached and inquired as to whether he had dumped his tanks and if so, where. He said no, he had just gone to get fuel but reported I could find a dump site south in a state park off the next exit. I would like to report on the beauty and points of interest of Chumqua state park but I cannot. I stayed long enough to dump tanks and pick up water. Next stop, Salem.

Some time ago I tested a strategy of just "wandering" in to a town or any place new and allowing the universe to guide me in Kent which is how I found a cool little parking strip next to the freeway officially designated "RV Parking" complete with a dump maintained by the city of Kent. I have since seen this location listed in several of the boon docking databases but I found it by "chance" simply allowing it to happen. The strategy is to exit the freeway at the first exit to the town or city, not the main one if it can be avoided. Try to find something like a Fred Meyer or preferably a Walmart but a safeway will do. Any place it will be safe to park for an hour or two minimum. And start walking.

I am writing this in a state park. I like state parks because (so far) they are natural and interesting. So far they also lack internet access so this will not be published until I return to town.  
These last few days  
I am finding that I have no desire to visit any of the places I have been one last time before I leave. I am packed and ready to go and wish only to get on with it. I am painfully aware of the memories good and bad that lie on every corner, each familiar door step, park, shop and theatre. I have become unwilling  to risk another ambush of nostalgia. I do not want to hang out at any of my favorite local parks even if the weather didn't suck. I desire with a pasion to visit a park I have never seen, to read a placard or brochure describing events and persons that did things there.  
Yet I am still in dreary Seattle waiting to finalize just a few more details.

I grow impatient.  
This place thirty years ago  
Wow. If you had told me thirty years ago that I would be sitting in a Walmart parking lot in a motor home typing on a computer finalizing preparations to head south I would have asked a couple questions and thought you were talking about the coolest thing I could imagine.  
If you told me how I would get here, I might have declined.  
I know that I needed to lose everyone and everything to get here. I don't know what higher power looks like but I know one has been in my life all along.   
I don't much care for the word god; because of the christians, but I have reached a point where I do not give a rat what you think when I say the word god in a sentence and move on without qualifying what I mean and that I certainly don't mean some gray haired old man that purportedly created the universe in six days and then sent his ONLY son to a tiny little rock in the corner of an insignificant galaxy to die for a bunch of careless bipedal animals. That crap is just silly\!  
Yet here I am about to embark on another adventure, an adventure I dreamed of as a young man but always found innumerable good reasons not to dare.  
The only family I have left is my Mom and she lives a long way off in a number of ways. Not the least of which in the aforementioned silliness. Also geographically. On the other side of a continent.  
I lost my first true love to a technological tragedy (read car crash) almost right away. Just after the first year and my partner of nearly twenty six years to a disease of stupidity. Lung cancer.  
I had two younger sisters and part of me still wakes up from dreams thinking they are here.  
I lost my Dad many years ago to mindlessness and to actual death sometime last year.  
I live in a small motor home with almost no possessions I would like to say entirely due to an altruistic discipline of simplicity and conservation but must admit that I don't seem to fare well with landlords or creditors of any nature.  
And after thirty five years of relentless infernal rain in this soaking rotten hell hole called Seattle I find myself traveling light and away.  
I paid a high price for what I don't have today and intend to enjoy it to the best of my ability.  
On to the questions I would have asked:  
1\. What's a Walmart? There was nothing anything like this then. On this spot there might have been a small grocery store run by a small family that served everyone withing 4 or 5 miles of here and some would walk. There was a grocery store near here if not right here back then if I remember correctly and not much more.  
2\. A motor home? In those days I envisioned life, actually had some experience with life in a VW camper van. A converted school bus was about as advanced as my thoughts would have been capable of. I would have imagined it with a wood stove and kerosene lamps. No thought of a toilet let alone a shower. And a hot shower at that\!  
3\. Computer? Could you repeat that? What's a computer? Actually, I knew a thing or two about computers as I had used the one at Florida State University to calculate the average number of bicycles my friends had just a few years earlier back in the days when data transfer rate was how fast you could get a pallet of punch cards across the warehouse.  
In 1972 or 73 a couple that were friends of my parents stopped by the twelve acre ranch we were living on in British Columbia in their International Harvester Travelall to stay a spell and make a batch of candles to sell at a fair. I distinctly recall being in the circle and passed the joint just like everyone else. They made some cool candles. They traveled about the land in that Travelall and I thought that was the coolest thing anyone could do.  
And now I am off to travel about the land.  
I don't make candles, I break computers.  
Millersylvania State Park

It is my contention that one can more thoroughly enjoy a simpler life.

Stayed at Millersylvania State Park.

This picture was in the display at the entrance.

These guys made stuff like this latch.

Cool, huh?

The buildings are American architecture. Art deco in lincoln logs.

Well, maybe not. But I like the three step thing. It's not really structural, it just looks cool.

Time to Go  
Decided to spend the day at Silverlake park after dumping and filling tanks. Stayed in the north rest area last night.  
It is raining in the Seattle area and weather on the internet sez it will for the foreseeable future.  
It is time to go.

All the reading, the gearing up, the thinning down are coming to the reality. Time to leave the relative safety of the Greater Seattle where I have lived the last 35 plus years and hit the road. At some point in the next few weeks I will point the rig south and start driving towards burningman and not come back until May or so.

Update: No burningman this year. It was all I could do to actually head south. The universe seems to have a different plan for me.  
On Style  
I am homeless and unemployed and doing it in style. I wear a suit because I am awake. Yes, I need fifteen pairs of shoes. And a dozen hats.  
   
 I detest poor quality and wish to vilify those who peddle it. I think there is a correlation between style and quality of a culture. It seems that the style of the day is the t-shirt and jeans. Representing a complete lack of originality or concern. And a profound laziness. Qualities equally apparent in current culture's attitude towards quality of life in general. Real men go to the game dressed as men, not as players. What is with all the ball caps? And don't get me started on THOSE trousers\! And why so many damn t-shirts? A ripped and not very clean T-shirt and torn jeans are appropriate first date attire\! That this culture has slid so far downhill underclothes and work trousers are appropriate evening attire is appalling.  
   
 I'm thinking the suit, tie and fedora could be the mark of the new subversive.  
Demystified  
Returned from Leavenworth. Spent the last week and a half disassembling, cleaning and building the front of my motor home. HMS Escape has a steamer trunk for an overhang now. I will post a picture soon.  
   
 I am completely demystified about the construction and repair of motor homes at this time.  
How little I know is a constant source of enjoyment for myself and others.  
What the hell is charm?  
Hung out at Greenlake, worked on the internet and went for Thai food with Artists.

I want to be charming. I have no idea how. So I read this: http://www.wikihow.com/Be-Charming. I was told I was charming; had charmed someone twice at first thursday. I was in unusually good form and good condition. Spiritually fit. This is clearly something that will take a lot of practice.  
Interesting Spaghetti  
Henry made vegetarian spaghetti with smoked paprika without consulting anybody or a cook book. Quite a lot of smoked paprika. Interesting.

I've mixed stuff together that I was pretty sure would explode. I've been right and I've been wrong. Imagine being wrong making a cake and instead having an explosive and subsequently, an explosion. There just isn't any other way to discover something than to take a risk. Or investing in a stock and living on your own island or in a trailer. Not all gamblers win, not all adventurers found interesting things, not all explorers returned. But to never try? To see a possibility and not experiment, suspect something and not test, to imagine and not seek? I can't.

I want interesting spaghetti now and then.

Just a day  
Monday morning at Greenlake. Pete's coffee and drive up to the old house in Shoreline.  
Do a little quick electric car research and head back to Greenlake to check mail.   
Then Ballard and the Matador.

In the midst of a universal storm when it has a mind to change everything a day that just proceeds without incident can be very refreshing.  
A whole day at Greenlake  
Coffee at Pete's on Greenlake again and a bunch of internet work getting ready to actively maintain this blog.  
Also added Google apps to elonn.com. And chased old email into new account.  
Walked the lake with a couple buddies and took a nap.  
Then more internet work and that's it for now.

Two batteries and a stock converter are inadequate for using this desktop "all in one" more than an hour or two a day for a day or two. Later I'll add at least one more battery, move them to under the steps and upgrade the converter to an inverter/charger.  
Saterday BBQ  
Started the day with coffee at Pete's and a walk around Greenlake.  
Rode a bus out to an old friend's for a BBQ and back to the Greenlake night camp around midnight.

Buses are a great way to get around without using a bunch of fuel.  
Usually the local bus system has a website that can do route planning.  
Independance Day  
Spent the last couple days puttering around moving stuff I will leave behind.  
Stowed everything, disconnected from shore power and headed out to some friend's to blow stuff up.  
Then down to Greenlake for the night camp.

 Greenlake has has a road part way around that lies between the lake and the lake front houses. Here and there the houses set up above street level with a wall rising from the sidewalk. These are good places to park without becoming the view out someone's living room window.  
tcp/ip  
"The biggest mistake the government ever made was to give away tcp/ip. With it, the people might take back the world."

I can't remember how long ago I said that for the first time. But today is the 25th anniversary of the day the transmission control protocol/internet protocol became the world's networking protocol suite of choice.

Twenty five years. The first of the year in the dead of the winter, 1983\. I was still one year away from graduating from Cornish. Half a year behind schedule. I did not own any kind of computer yet. I don't think that from within my bohemian, sheltered artist lifestyle, I even knew there was such a revolution afoot. I had used the big box at Florida State University to calculate the average number of bicycles each of my friends owned sometime in the late 60's when "data transfer rate" was a factor of how fast one could get a palette of punch cards across the warehouse. My, how far we have come.

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\* end lonnatic \*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\* begin lonn-notes \*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
I pulled this section off blogger. 11-19-2008 2008-11-19

      

        
bookmarks  
other blogs:

http://littlervadventures.com/default.aspx  
Still in Santa Barbara  
Looks like the work orders I bid in LA were given to another tech. I thought Michael expected me to do them. Don't know what's next now.

I walked up and down State St in Santa Barbara today. Lots of California girls.  
Gratitude month  
When my expectations rise faster than my situation improves, I am forgetting to be grateful.  
for every day...  
I just couldn't ignore this on the linuxformat.co.uk forum.

"It is my utterly unbiased opinion that for every day you don't run Mandriva on your Eee, Baby Jesus eats a kitten."   
AdamW

Wow  
Looks like the City of Lost Angels next  
Woke up on El Camino Real across the freeway from the Walmart in San Louis Obispo that does not allow overnight parking.  
Big Sur at night  
I don't know whats wrong with me. I drove all the way through Big Sur in the dark. I guess I only need so much California coast in one trip. I went to Point Lobos State Reserve which is really nice but it started raining and after a while I was soaked through, exactly the thing I left Seattle to get away from. So I cut the stay short and went to see the Bixby bridge. I think I drove over it in the blinding fog and driving rain. I never saw it or even know when I drove over it. I thought about stopping for the night several times but the wind was so strong it drove the fog like penatrating rain and I had no internet coverage and wanted to get some work done. (play with the new   
Eee) So I drove through in the dark. Now I am in Morro Bay, in an Albertson's parking lot. I was just going to get some breakfast  groceries and look up someplace to stay but there were a couple rv's parked here already, slides out and levelers down, I decided to crash right here tonight and figure out what's next tomarrow.

I like the Eee. I like not having to worry about power anymore. That was making me crazy. I like everything about it. I will never get used to the keyboard but I can just plug in a full size mouse and keyboard once I am landed somewhere. Later I'll probably get a big screen for it too. But it fits in my small Filson shoulder bag and uses hardly any power. I don't need to worry about being online too long and running the truck just to charge the batteries for the computer anymore.

Pure joy\!

I'll try to give some more details about the box but there are already some thourough reviews out there. I got the brain dead 4 gig Asus Eee PC 900A. No camera, no bluetooth, $300 out the door. So much computer for so little money. Astonishing\!  
Woke up in the Walmart parking lot in Marina. Bought an Asus Eee PC yesterday. Don't need to worry about power for the computer anymore.  
Back to Monterey  
We spent the weekend in the Thousand Trails park between Morgan Hill and Gilroy. Got the batteries all charged up, took three "hollywood showers," washed the rig inside and out, spent way too much lazy time surfing the web and did laundry and ironing. Also worked on the new bicycle a little. It rained like hell all day saterday so that kinda cut down on real stuff hence the lazy time on the web. I learned a little bit about something I think and got caught up on the Fedora Lounge and Escapee's forums.

Now we are back in civilization working on checkout stands. POSs we call them, Point Of Sale not, well, what we would rather call them most times.

Got the new bike some pedals and a cable lock, adjusted everything and discovered the main grip shifter is broke. No wonder it shifts funny. Need a new one, will probably glue this one. This bike is just to hold me over until I can save up enough for a real, new bike.

And, picking up an Asus PC 900 Eee friday, probably new from Best Buy. Maybe I'll write a review.

It's raining in Watsonville but only for today they say. I think we'll hang out in Monterey and go to the Aquarium this week and try to hit the Boardwalk in Santa Cruz this weekend.

Thousand Trails at Morgan Hill  
A month or two ago I was looking at earth with Google Earth seeking a place to boondock somewhere, I do not recall where. I happened upon what was clearly a large and very nice RV park. I could tell it was nice because there was a lot of space between the lots and a lot of green space around the park. All this from satelite photos. Cool, huh? It took a few minutes to ascertain that it was a Thousand Trails park and a few more to discover that Thousand Trails offers a four day, three night introductory freebee if you sit still long enough for the sales pitch. I resolved to do so some day and filled out the form.

A few days ago the thought crossed my mind "about now might be a good time to try out Thousand Trails." Not more than two days later a sparky young man from Thousand Trails called me and set up a weekend in the closest park, Morgan Hill.

During the sales pitch I was informed that Thousand Trails owns Resort Parks International, RPI, which is a  
Introduction  
It's just one ride and it's short. Live it like that.

I travel. Aimlessly. In a motor home with two parrots. I miss my friends in Seattle but I do not miss the weather. I make things, I paint things and I walk, well dressed, on the street. Flaneur. 

I like Art, music. life on the ground, parrots.

My favorite music Changes every day. Singing Daisy Bell and Let the Sun Shine In lately. (Let the Sun Shine In is a war protest song) One makes me smile, the other makes me cry. They are your children for F\*\*k sake\! Vote\!

My favorite movies are Hair, Stranger Than Paradise, THX-1138, Buckeroo Bonsai, 

Although I no longer watch television at all, my favorite shows were Wild, Wild West, Mission Impossible, 

I am:  
live in a motorhome with parrots seeking simplicity and clarity have an art degree and uber geek walk on the street have a vision of a better world a better direction if we had personal responsibility and vilified those that do not dress with respect people treat this old hippy well when I dress well commited to excellence living the dream hell, just paint it.  
Alone  
Now and then, too often, I catch myself thinking, preparing to say out loud, "hey, let's ..."  
Brandi Carlyle says "these stories don't mean anything when you've got no-one to tell them to."   
I'm looking at a dating website a friend I made in Technical School started and ...  
rain  
It is pouring fucking rain.  
I hate pouring fucking rain after the first hour. If it wants to rain for an hour or so, cool. If it wants to rain all fucking day, time to move.  
The Path Here  
Every turn the Universe has made several stones available to choose as a path and each time there has been a stone in this direction.

We do have choices and we do make them but how they all fit together is far too complex for me or any single person I know to understand. Everything is for everyone; you are here for me at this moment, the advertisement on the passing bus is for me and for the person that sees it in the next moment. How it effects me is shaped by every other thing in my experience right now and the same for the next person.

I am slowly working my way south by making choices of which work I chase. I choose work within current range in the southern part of the radius.

Often times I make choices within range or that I believe I are actually possible or I am capable of, avoiding what I fear and that which I feel incapable of in the general direction indicated by erroneous opinions based on incomplete and false information and assumptions. 

I have no real idea why I chose to go this way. I have always lived a life not based on the going standard. Sure, I was raised by Mormon Hippies living like two garbage trucks colliding but I made the choices. I could just as easily gone hard core normal. If Sue had not been killed, if high potency marijuana showed up a decade later, if I wasn't an alcoholic I might have married, bought a house, had kids and a career and loved all of it and retired to live in a motor home. Whatever\!  
On Strolling  
Beau Brommell and Fred Astair wanted nothing more than to be seen. That is what a Dandy is. Flaneur is about getting out on the street with the people, well dressed, well educated and well informed. Out to learn more by direct observation from the people living it today.

A huge part of what has caused the problems evidenced by school shootings and the like is the business district and urban america. these are not designed to be walked. the pedestrian culture cannot exist where there is nowhere to walk. Store fronts separated from the street by metric acres of parking lot, "Gateway" malls surrounded by sidewalks never intended for anyone to actually walk on, installed only to meet code.

In order to be a member of a community, one needs to see other members of the community every day within earshot and eye to eye.

I have no business talking about any of this. I am never in a community for more than an afternoon or a couple days at most.  
it's all about parking  
George sez "there is nothing to fear but fear itself" in reference to finding someplace to park for the night and I tend to agree with him. I have found that if I let it be it be fine.

There are a ton of resources for finding cheap or free places to park. There are the Walmarts that have become a roll of the dice as to if they have been over-ruled by local ordinance forced through by local expensive campgrounds  
Base Jumping Raven  
Yosemite National Park was the first land set aside to be protected in the United States as the Yosemite Grant. Originally, Abraham Lincoln signed the first park bill in 1864 setting aside just the valley and Mariposa Grove. Mariposa Grove is where Galen Clark, a conservationist who had been diagnosed with consumption and given 6 months to live, went "to take my chances of dying or growing better, which I thought were about even." He spent the rest of his life there educating people on the wonder of the Sequoias and lobbying successfully for their protection. He died at 96 years old. 

Two years later the Yosemite Valley and Mariposa Grove became a State Park and in 1890 the area surrounding the State Park became a National Park. In 1903 while camping near Galcier Point together, John Muir convinced Theadore Roosevelt to unify all three areas into one National Park which he did in 1906 creating the Yosemite National Park we know today.

I hiked up to the Museum in Mariposa Grove looking at trees and birds and squirrels and chipmunks, listening to birds of all sorts, smelling the burnt land left by "managed fires" that had been set recently along the trail and other smells I remember of California from when I was there as a child. It's not much of a Museum but a fine destination none the less. It is a small, long cabin with a porch running the full length of the front with three steps also running the full length of the porch. A large black bird was trying to get up the courage to climb these steps to get to a back pack left unattended and open a little too near a couple entirely involved in attempting to fashion some sort of child carrier on the man out of an enormous scarf. This bird eventually gave up and went about other business. Later, near the trailhead chatting with a Tram driver giving her passengers a stretch, the conversation turned naturally to birds and she informed me these large black birds were Common Ravens. She also related that she had befriended one up by the Museum that had a penchant for backpacks. I told her I knew her bird.

Glacier Point, where Teddy and John Muir camped, is where one goes for the spectacular view that is the attraction to Yosemite National Park. According to one of the many informative plaques displaying historical information, trivia, maps and descriptions of features it is some 3200 feet above the floor of the Yosemite Valley and overlooks fully one quarter of the park. One such placard presents "Overhanging Rock" at 7200 feet, presumably above sea level. Overhanging Rock is the quintessential rock in every other episode of The Road Runner inevitably bringing about yet another demise of Wile E. Coyote. I had been aware, audibly, of a a Raven in the vicinity. Ravens have a peculiar call I will not attempt to describe here. A short time later, this Raven landed on Overhanging Rock where he raucously announced his presence until he had gathered an audience of a dozen or so tourists and photographers whence he calmly and deliberately stepped off the edge. Nose first, wings folded, out of sight. I don't know if he was inviting us to join him or saying "hey, watch this\!"

A Base Jumping Raven

original tribe.net weblog  
I grabbed this from my original weblog on tribe.net.

My Blog  
boondocking  
iv'e only been doing this for four months now. upgraded from a chevy van to a 23 foot four winds class c one month ago. learning how to dump tanks, where to get propane. don't know where to reliably get water yet. still so much to learn.  
Sat, October 27, 2007 \- 11:35 AM — permalink \- 0 comments \- add a comment  
post an entry  edit this post delete this post  
boondocking  
officially a member of the escapees. graduating class of 2007\.  
still getting a grip on how this works.  
Sat, October 27, 2007 \- 11:26 AM — permalink \- 0 comments \- add a comment  
post an entry  edit this post delete this post  
Fitness  
Got my key to the fitness center in the building I work in yesterday.  
Wed, June 27, 2007 \- 7:58 AM — permalink \- 0 comments \- add a comment  
post an entry  edit this post delete this post  
Boondocking  
I've done it. I've escaped. Right now I am sitting in the van in a KOA in Kent. Next to the river. Next to a wildlife sanctuary. A short walk to the rest of the world, the am/pm, a starbucks, over priced gas. But right here, right now, all is quite inside.  
I boondocked all this week. Next to the Duwamish, the Tukwila park and ride. Bathing out of a bucket, shaving with cold water from a nalgene bottle. Pissing in an orange juice container.  
the day i commited to this, I got a good job. The universe is telling me what to do. It, god, has been telling me all along. I think I might have started listening.  
Thu, June 21, 2007 \- 11:43 PM — permalink \- 0 comments \- add a comment  
post an entry  edit this post delete this post  
strolling  
I want to stroll. I want to make a cup of coffee and walk out onto the promenade and stroll a spell. See the folks I see almost every day and a couple I have not seen in a while. Talk about the kids, legislation, art. Stroll.  
Sat, February 10, 2007 \- 8:15 PM — permalink \- 0 comments \- add a comment  
post an entry  edit this post  
Going to Yosemite  
I was offered some work spread all over California so I put together a route that gives me almost a week off, puts me in the SKP park in Coursegold, California about thirty miles south of Yosemite.  
Holding Tanks  
rest stops  
latex gloves  
the good hose. not walmart, camping world.  
drill the caps and a wire. I used a brazing rod.  
Work dragged me from Fremont California up through the central valley and into Santa Rosa. I am in a Walmart parking lot south of Santa Rosa in Rohnert Park, a planned city modeled after Levittown in New York, the first "mass produced suburb." Levittown was built between 1947 and 1951, Rohnert Park began building in 1957 and was incorporated in 1962 as a city separated from its original township, Cotati, which incorporated the following year and is one of two american cities based on the hexagon.

I think this part of california is more difficult to park in than Seattle or Oregon. But it is working so far and experience has shown that it just gets easier as I become more familiar with the landscape. 

Fremont California in no way resembles my old, beloved Freemont Washington nor the civalized mundaneity Fremont Washington has become. The central valley appears to be a sweltering hell hole pock marked with "Gateway Malls" and thousands of square metric miles of ticky tacky they don't even bother to paint different colors where there must be some rule that if the vehicle is moving the throttle valve must be in the fully open position. Some kind of advanced Californian fuel economy strategy. The North Bay is much nicer both aesthetically and personally so far.

Santa Rosa is surounded by groovy little towns like Sebastapol and Petaluma with Arts Councils, old, old architecture, vintage shops, bicycle shops and coffee houses. I might hang out here for a while.  
Just might work out  
thinking the work god might not be so much plural as environmental like food and air.

If the truck burns a gallon of gas idling for two hours it is going to take me a long time to use enough gas to pay for a laptop.

I'm in California. Everybody involved in the Field Tech stuff encourages me to keep doing it and it will "break through." This is the life I thought I wanted and this is the life I have. Now to add art.  
Headed to the last gig in Santa Rosa; was going to go to the Camping World in Fairfield but spotted a Walmart in Dixon and decided to see if it had the no overnight parking signs. It does not, so I think I will stay here and stock up here in the morning.

I spoke to the Director of Operations at Fieldsolutions and learned more. He asked me to send an email reminding him of our conversation and a list of the bids I have outstanding now. He will try to get me lined up with the bids and some Dell work that is coming up. I feel better about the future with this outfit.  
This might actually work.

Now I am FLS with FieldSolutions.  
While in an RV Park  
Charge batteries  
Ironing  
Laundry  
Refrigerator on electric  
If there are showers, use em.  
Charge batteries  
Check water in batteries  
List stuff on ebay  
Wash the rig  
Microwave potatoes, etc.  
Dump and fill tanks  
weblog  
Did I mention charging batteries?  
While the generator is running  
Ironing  
Microwave  
To Do  
I'll give this a try  
oil change  
replace front plywood  
paint trim  
paint rig  
tail lamps  
work on email list  
rear bumper stuff  
BLM spot for the week  
birdie fruit  
dump and fill  
propane  
groceries  
computer table by drivers seat  
stash old computer under bed  
clear coat floor  
clear coat overhang  
paint wheels  
escapee event  
bird space in overhang  
outside aviary  
tailor suits  
now what?  
In Fremont California with nothing to do for a couple days. The next couple are in Sacramento area.  
parking in cal  
I'm parked in a cul de sac behind one of the walmarts in fremont that does not allow overnight parking.

I parked in front of an eagles hall last night in el cerito.

Night before that at bob and joy's on bethel island.

Still have not heard back from fieldsource about the work I bid for the next couple weeks.

I don't know how this works yet and I really need to right now.  
California  
It cost a lot to get here.  
So far, I don't like it here, but I think it's fear and such. My attitude is a little fucked up because of money and it appears at first glance to be harder to park here than Oregon.

I'm fairly confident I have rendered unemployment insurance a no go moving forward. It is up to me to make enough to survive now. The field work I bid and got to get me down here is going to cost about as much in fuel to do as I will make.

My crappy bicycle I never should have bought got stolen in Ceritis last night sometime. Probably while watching Harod's movie.

Harod's movie is great.

I very much want to get this rig into full art vee configuration and I want to go to more art car events but there are only a couple of those people I really like. Most of them are just weird drunks.

My google ad account got suspended. WTF? Maybe I don't like the new google as much as I used to. I don't know. Needs more research.  
Going to California  
Finished the work I found in Oregon and it is raining.  
Gotta go.  
Off to California. Have some work in the San Fransisco Bay area next week and this weekend is Art Car Fest. Should be fun.  
Simplicity opened the door to ...  
I am impressed at how deeply and thouroughly the depresion that has surfaced after removing the normal daily stuff has become. Page 86, etc talks as much about self pity and remorse as any of the rest. Maybe I just need a little time and exercise to get past this.  
Full Time  
I am member 99048 of the Escapee's RV Club graduating class 2007\.  
Graduating class means that is the year I went Full Time.

What does it take:  
Every time I find something written about full timing in an RV, there is a section titled something like "what does it take," or "are you made for the full time lifestyle?" And there will be a list of qualities one needs or does not need like adventurous, curious, boring, etc. One I otherwise liked suggested that if "are you happy where you are" was yes, then you were probably not made for the full time life and I have a different view. Sure, if one has a burning desire for change that will help them as they move around the country not planting roots again for a while if ever again at all, but I suggest it is also equally important to have been satisfied with what one had and where they were. It brings to mind a anecdote I heard long ago that stuck with me to this day and goes like this: (my version)

An old man was sitting on his porch watching his neighbors pass when along came a stranger and inquired, "I just moved into town. What are people like here?"

The old timer asked "well, what are folks like where you're from?"

The newcomer replied "not so nice, quite mean and self-absorbed really."

"That's pretty much what you'll find here." the old man reported.

Shortly, another stranger approached and asked the same question. The man from his porch posed his earlier query and this stranger replied, "Folks back home are great, the best people on earth. I'm really going to miss them. Out-going and fair and would never let a friend down or a stranger go hungry."

"That's pretty much what you will find here, neighbor. Come on up here and set a spell. I'll introduce you to a few."

There are many versions of this tale and not a single one true either I'll bet. But I believe the point is rock solid truth anywhere with anyone. And terribly important to anyone considering going full time in an RV.

the story of the guy on the porch and the two nieghbors. "Pretty much the way you will find it here."

the only people that ever said anything to me were people that just wanted to tell me their story.

a lot of the sites are for retired couples that have a house with equity full of stuff. I'm from the other side of the tracks. Karin and I had broken up for good when she was diagnosed with cancer. I only moved back into the old rental house to help out while she died. And no, I'm not a saint. I was looking for work and needed a place to live anyway and I wanted to make sure no one else got our birds. It was the right thing to do, just don't think I did it for entirely the right reasons. I highly suggest this as a life strategy by the way. Go ahead and do the right thing for the wrong reason. That way, later, sometimes a lot later for me, I will have done the right thing so I will not have been living with any regrets and I can still work on the reason as long as it takes.  
simplicity and the escape  
"Simplicity, simplicity, simplicity\! I say, let your affairs be as two or three, and not a hundred or a thousand . . . keep your accounts on your thumb-nail. . . . Simplify, simplify. Instead of three meals a day, if it be necessary eat but one."

Henry David Thoreau (Where I Lived and What I Lived For)

We have been admonished all along by the likes of Ghandi and Jesus, Thereau and Ram Dass. Get rid of your stuff; physical mental and emotional, and keep it simple. Here, now. At some point in my life this started looking like good advice I did not fully understand. How could I think I truly understood these ideas, embraced these ideas and still have all this stuff? A kitchen with many, many drawers full of stuff. I knew pretty much where everything in that room was. A "to do" list that scrolled onto the next page\!  Literally tons of stuff in a shop that required more tons of stuff outside in materials racks and sheds. Bedroom closets, bathroom closets, night stands, good god how far can this go on? A pile of plans I routinely admitted just were not going to get done. Glove boxes in three cars. How can someone with all this stuff claim to have even a glimmer of a clue what Thereau is talking about? Honesty eventually took over and I admitted this all looked like good advice, I sincerely believed these people were telling me the truth, but I just wasn't getting it.

I developed the idea that this, as I liked to describe burningman, was "something impossible to describe from the inside and impossible to understand from the outside." I had heard things like "one cannot think their way to a better way of living, one can only live their way to a better way of thinking" and, one of my favorites, a quote from Ray Bradbury: "You’ve got to walk up to the edge of the cliff, jump off, and build your wings on the way down." I had to live it before I could think it. How?

I have dreamed of living on the road, free, "mobile" as The Who put it, since early life. It seems to be a normal, common dream among people. We were nomadic originally. Perhaps it is genetic, primal, whatever. A friend had said, "if you want to get rid of a bunch of stuff, move onto a boat." It was a jest but the truth was unmistakable. The challenge for me with a boat is it is difficult to step out of a boat into a grocery store. Perhaps a motor home?

So I moved into a motor home. And now I think I get it. 

“The ability to simplify means to eliminate the unnecessary so that the necessary may speak.”

 Hans Hofmann quotes (German Painter, one of the most influential art teachers of the 20th century. 1880-1966)

“We have grown literally afraid to be poor. We despise anyone who elects to be poor in order to simplify and save his inner life. If he does not join the general scramble and pant with the money-making street, we deem him spiritless and lacking in ambition.”

 William James quotes (American Philosopher and Psychologist, leader of the philosophical movement of Pragmatism, 1842-1910)  
running log  
monday, september 1st rolled into Salem and found the SOS Club and the Walmart by the park.

Tuesday, September 2nd went downtown for disappointing coffee and hung out in the park.

Wednesday, September 3rd was going to go back into town for "first wednesday" but got invited to a birthday party in the park.

Thursday, September 4th, I had my lunch at a concrete picnic table encrusted in old and failing paint originally the color of turquoise that was losing a long fought battle with rain forest moss. A lunch consisting of a sandwich made of my favorite sweet dark whole wheat bread, crunchy peanut butter and the magic shich is named asiago enhanced with the chips on sale that seemed most appealing at the moment, this time BBQ Ruffles washed down with an icy cold A\&W Root Beer from a can. I keep a stock of sodas in the fridge largely for the thermal mass.  
Drove out to Silver Falls State Park stopping in Stayton and Sublimity.

Friday, September 5th spent the day at Silver Falls getting some real exercise.

Saterday, September 6th went back to the park and hung out with Donald and Crissie mostly.

Sunday, September 7th all day at the park just hanging out. Walked over to look at the Winco in the evening. and stayed in the walmart by the park.

Monday September 8th installed a curtain on the rear window and not a lot else.  
stayed at walmart? which one?  
worked really late starting at 10 pm

Tuesday September 9th  
worked really late starting at 10 pm  
walmart on lancaster to pick up 20 gallons water to...

2008-09-10  
worked really late starting at 1 am  
drove to 2nd rest area south of salem the morning of the 11th. 

2008-09-11  
woke up in the rest area and drove to albany. Stopped at Knox Butte to dump and fill.  
bought a frypan and some bird food and cooked stuff I got from winco.  
Stayed in rest area north of Eugene.

2008-09-12  
drove to skp park in sutherlin  
chaos  
It is ok it the "notes" blog is total chaos for a while.

The sign sez this park is dedicated to the memory of Salem's first park superintendent. "He inspired a city to look towards the future."  
Resurgence Art Deco  
There will need to be an article on "resurgence art deco"  
I like the idea of Resurgence Art Deco but I recognize that whatever I do will be called Steampunk because that is the word today. I could be antagonized by the tendency for Steampunk to be the purview of the technically challenged and relatively unoriginal but that might jeopardize my enthusiasm. So much of the "steampunk" I have found seems to be constructed of toys and junk for the sole purpose of appearing to be toys and junk. But I cannot deny that the best of it, that which stays true to purpose and lets form follow function whenever possible appeals to my aesthetic sensibilities as much as anything I would call resurgence art deco so Steampunk it is\!    
\--------------------------------------------------------------------  
And the Adventure Begins Part One  
August 30th 2008 began much like many other days; with no sense of urgency nor even   purpose. This is the day that the Good Orderly Design of the universe allowed me to depart on my new adventure.

I am running from the rain. Refusing to have my life slip away in the service of something I do not enjoy or even care about. Refusing to fail to live.

So I ran away. So I packed up and headed south. I may not have everything I need. I may have some things I will not need. Enough thinking and preparing is enough.

I am willing to accept the result of doing what appears to be the next indicated thing at the time.

Overall these past few days have been a fine introduction to full timing in a motor home. Some time ago I was standing in the local thrift store when a worker there set a musicians equipment case on the floor right in front of me. I know what these cases go for on the open market so I was surprised and pleased to note this one had an impossibly low price on it. I thought "this in mine", picked it up and took it "home." As part of my final details to leave, I listed it on Craig's list, hoping to make it one less thing I would leave in the trailer at Dave's. I had resigned myself to the apparent fact that I would need to endure another week or so of rain while waiting for another UI deposit when a young man called, clear as could be on the value of the case and eager to close a cash deal on it. There was my fuel enough to get free of the rain.

I hoped to be clear of the rain in Portland so I pulled off the freeway there and followed the signs to city center and the general direction of Martin Luther King Junior Street or Way or whatever until I found a good place to park next to another freeway behind a Pepsi Cola bottling plant. And took a walk for the first time as a real boon docker. An escapee.

Every city has a Martin Luther King Junior something or other named street and it is always in the most interesting part of town. I found the vintage shops, the coffee houses with the freshest art in the city poorly hung and badly lit. And tattoo parlors, bicycle and skate shops and an ad hoc skate park under a bridge among the places the "homeless" camp. I am "homeless."

Portland however, was not where I was to stay for any time. Marcus had commented that people from Washington drive through Portland. No difference to appreciate. The ensuing rain proved this true in my case at least. Onward.

The next rest area south of Portland Oregon is a beautiful heavily wooded and spacious park of a rest area. This was to be my first stay in an Oregon rest area so I was interested in what the rules governing usage of Oregon Department of Transportation rest areas might be. I found that among others, the rule of most interest to my situation was not stay more than 12 of any 24 hours. More lenient than Washington State which asks "please limit your stay to 8 hours." Although Washington's rule has never been enforced on me. I learned while chatting with a gentleman I met strolling the grounds that several of the other motor homes on site at the time lived there. Oregon apparently enforces their rest area rules as stringently as Washington. At one time this rest area had an RV dump station but it had been filled in for some reason. Monday morning I had been traveling for a couple days and taken as many showers and it was time to pick up water and dump tanks. While writing a bit, having breakfast and strolling the grounds some more a neighbor packed up his rig leaving his dolly and car behind and drove off. On his return I approached and inquired as to whether he had dumped his tanks and if so, where. He said no, he had just gone to get fuel but reported I could find a dump site south in a state park off the next exit. I would like to report on the beauty and points of interest of Chumqua state park but I cannot. I stayed long enough to dump tanks and pick up water. Next stop, Salem.

Some time ago I tested a strategy of just "wandering" in to a town or any place new and allowing the universe to guide me in Kent which is how I found a cool little parking strip next to the freeway officially designated "RV Parking" complete with a dump maintained by the city of Kent. I have since seen this location listed in several of the boon docking databases but I found it by "chance" simply allowing it to happen. The strategy is to exit the freeway at the first exit to the town or city, not the main one if it can be avoided. Try to find something like a Fred Meyer or preferably a Walmart but a safeway will do. Any place it will be safe to park for an hour or two minimum. And start walking.

This is how I entered Salem. First exit and right there a Fred Meyer. A little strolling led me to a Salvation Army half way house with a couple young men hanging around the front porch. I asked one if he had an AA schedule. He had one stuck in a bible in his backpack which he said I could keep as he had three more upstairs. I asked if he knew of a good meeting and he said anything but the "SOS Club." So, naturally, I had to go to the SOS Club. There I was given the grand tour by a gray haired firecracker of a woman who also treated me to a cup of coffee with 1/2 and 1/2.

I believe Thoreau and Ghandi and all those that demonstrated in some way that they had something to say that I could trust when they suggest that I live simply.

I am writing this in a state park. I like state parks because (so far) they are natural and interesting. So far they also lack internet access so this will not be published until I return to town.

Part two coming up  
Southbound  
The drive south through Washington was technically uneventful. Emotionally, it was a mild roller coaster. I had few if any expectations as to what it would feel like to realize that all the dreaming, planning, getting rid of stuff and learning how to live in an RV had come to the reality that I was headed away for real. It occured to me somewhere around Olympia that it might take some time to truly sink in. 

I am having coffee I made in the last rest area in Washington where we stayed last night. My back is quite bad and I suspect I have caught a cold. However, it did not rain last night. Nor is it raining now.There is a severe weather warning of unseasonably cool temperatures this holiday weekend.

I need to go farther south.

I bid a few pieces of field tech work in Salem and Independence. They are schedualed for the 8th so I should find out soon.  
These last few days  
I am finding that I have no desire to visit any of the places I have been one last time before I leave. I am packed and ready to go and wish only to get on with it. I am painfully aware of the memories good and bad that lie on every corner, each familiar door step, park, shop and theatre. I have become unwilling  to risk another ambush of nostalgia. I do not want to hang out at any of my favorite local parks even if the weather didn't suck. I desire with a pasion to visit a park I have never seen, to read a placard or brochure describing events and persons that did things there.  
Yet I am still in dreary Seattle waiting to finalize just a few more details.

I grow impatient.  
This place thirty years ago  
Wow. If you had told me thirty years ago that I would be sitting in a Walmart parking lot in a motor home typing on a computer finalizing preparations to head south I would have asked a couple questions and thought you were talking about the coolest thing I could imagine.  
If you told me how I would get here, I might have declined.  
I know that I needed to lose everyone and everything to get here. I don't know what higher power looks like but I know one has been in my life all along.   
I don't much care for the word god; because of the christians, but I have reached a point where I do not give a fuck what you think when I say the word god in a sentence and move on without qualifying what I mean and that I certainly don't mean some gray haired old man that purportedly created the universe in six days and then sent his ONLY son to a tiny little rock in the corner of an insignificant galaxy to die for a bunch of careless bipedal animals. That crap is just silly\!  
Yet here I am about to embark on another adventure, an adventure I dreamed of as a young man but always found innumerable good reasons not to dare.  
The only family I have left is my Mom and she lives a long way off in a number of ways. Not the least of which in the aforementioned silliness. Also geographically. On the other side of a continent.  
I lost my first true love to a technological tragedy (read car crash) almost right away. Just after the first year and my partner of nearly twenty six years to a disease of stupidity. Lung cancer.  
I had two younger sisters and part of me still wakes up from dreams thinking they are here.  
I lost my Dad many years ago to mindlessness and to actual death sometime last year.  
I live in a small motor home with almost no possessions I would like to say entirely due to an altruistic discipline of simplicity and conservation but must admit that I don't seem to fare well with landlords or creditors of any nature.  
And after thirty five fucking years of relentless infernal rain in this soaking rotten hell hole called Seattle I find myself traveling light and away.  
I paid a high price for what I don't have today and intend to enjoy it to the best of my ability.  
On to the questions I would have asked:  
1\. What's a Walmart? There was nothing anything like this then. On this spot there might have been a small grocery store run by a small family that served everyone withing 4 or 5 miles of here and some would walk. There was a grocery store near here if not right here back then if I remember correctly and not much more.  
2\. A motor home? In those days I envisioned life, actually had some experience with life in a VW camper van. A converted school bus was about as advanced as my thoughts would have been capable of. I would have imagined it with a wood stove and kerosene lamps. No thought of a toilet let alone a shower. And a hot shower at that\!  
3\. Computer? Could you repeat that? What's a computer? Actually, I knew a thing or two about computers as I had used the one at Florida State University to calculate the average number of bicycles my friends had just a few years earlier back in the days when data transfer rate was how fast you could get a pallet of punch cards across the warehouse.  
In 1972 or 73 a couple that were friends of my parents stopped by the twelve acre ranch we were living on in British Columbia in their International Harvester Travelall to stay a spell and make a batch of candles to sell at a fair. I distinctly recall being in the circle and passed the joint just like everyone else. They made some cool candles. They traveled about the land in that Travelall and I thought that was the coolest thing anyone could do.  
And now I am off to travel about the land.  
I don't make candles, I break computers.  
simply make it available  
Wow\! I have been trying to find out how to be a pleasant person for a long time and I think I got it today.

I don't need to "tell" anyone anything.

That simple. If I feel like I have something that needs to be said (and I do), all I need to do is make it available and move on. I do not need to say anything more in a conversation than "I have a blog."  
taking it all online  
OK. Everything we do with computers will be done online soon. Long, long ago, it was common for a computer to sit on a desk connected to a printer and the wall for power and nothing else. No network, no bluetooth, nothin'.  
Today if a computer is not connected to a network it is useless or on an airplane. Still, the data is largly on the machine. More and more is on the corp server or mail server or one's blog, etc, but by and large most real personal important data is local. Outlook personal folders (shudder), financial software, those damn desktops.  
Soon, all your "computer" will do is connect you to your stuff.  
beginning of lonn-notes  
Everything dated before this was created/written in a different format somewhere else.  
Starting to gear up for burningman  
2008-08-02

greenlake, dave's, evergreen rv, helped Roger clean out ford box van, replaced broke stove vent on hms escape.  
Millersylvania State Park  
2008-07-30

It is my contention that one can more thoroughly enjoy a simpler life.

Stayed at Millersylvania State Park.

This picture was in the display at the entrance.

These guys made stuff like this latch.

Cool, huh?

The buildings are American architecture. Art deco in lincoln logs.

Well, maybe not. But I like the three step thing. It's not really structural, it just looks cool.

Silverlake  
2008-07-27

Decided to spend the day at Silverlake park after dumping and filling tanks. Stayed in the north rest area last night.  
It is raining in the Seattle area and weather on the internet sez it will for the foreseeable future.  
It is time to go.

All the reading, the gearing up, the thinning down are coming to the reality. Time to leave the relative safety of the Greater Seattle where I have lived the last 35 plus years and hit the road. At some point in the next few days I will point the rig south and start driving towards...

2008-07-29

Started the day by the Ship canal. cleaned cages and fed kids. Walked up to downtown ballard to get coffee. Marissa called saw me walk by the chai house. went back for overpriced bad coffee and a chat. then to cupcake place for good coffee and back to the rig.  
Leavenworth  
2008-07-23

Returned from Leavenworth. Spent the last week and a half disassembling, cleaning and building the front of my motor home. HMS Escape has a steamer trunk for an overhang now. I will post a picture soon.

I am completely demystified about the construction and repair of motor homes at this time.

2008-07-26 On Style

I am homeless and unemployed and doing it in style. I wear a suit because I am awake. Yes, I need fifteen pairs of shoes. And a dozen hats.

I detest poor quality and wish to vilify those who peddle it. I think there is a correlation between style and quality of a culture. It seems that the style of the day is the t-shirt and jeans. Representing a complete lack of originality or concern. And a profound laziness. Qualities equally apparent in current culture's attitude towards quality of life in general. Real men go to the game dressed as men, not as players. What is with all the ball caps? And don't get me started on THOSE trousers\! And why so many damn t-shirts? A ripped and not very clean T-shirt and torn jeans are appropriate first date attire\! That this culture has slid so far downhill underclothes and work trousers are appropriate evening attire is appalling.

I'm thinking the suit, tie and fedora could be the mark of the new subversive.  
Thrift Stores  
Visited most of the Thrift Stores on my way back to Greenlake. Value  Village twice.  
Went to Greenlake to check mail and then to Bob's to pick up some stuff I had stored there.  
Gave Ballard a good stroll and did a little shopping, cooked dinner and camped by Greenlake.

Some thrift stores seem nicer than others but I have found the only thing that matters is if this one has something I want.  
Interesting Spaghetti  
Walked around Greenlake with Dave D. and his friend and canceled mail forwarding. Then walked around the lake again with Henry. Had spaghetti over at Henry's with Bob and showed up at the Solution Group late. Then drove up to the north rest area to spend the night and dump and fill tanks tomaro.

There just isn't any other way to discover something than to take a risk.

Henry made vegetarian spaghetti with smoked paprika without consulting anybody or a cook book. Quite a lot of smoked paprika. Turned out O.K.

I've mixed stuff together that I was pretty sure would explode. I've been right and I've been wrong. Imagine being wrong making a cake and instead having an explosive and subsequently, an explosion. Opps. Or investing in a stock and living on your own island or in a trailer. Not all gamblers win, not all adventurers found interesting things, not all explorers returned. But to never try? To not see a possibility, suspect something, to imagine and not seek? I can't. I want interesting spaghetti now and then.  
Independance Day  
2008-07-04 Independance Day

Spent the last couple days puttering around moving stuff I will leave behind.  
Stowed everything, disconnected from shore power and headed out to some friend's to blow stuff up.  
Then down to Greenlake for the night camp.

Greenlake has has a road part way around that lies between the lake and the lake front houses. Here and there the houses set up above street level with a wall rising from the sidewalk. These are good places to park without becoming the view out someone's living room window.

2008-07-05 Saterday BBQ

Started the day with coffee at Pete's and a walk around Greenlake.  
Rode a bus out to an old friend's for a BBQ and back to the Greenlake night camp around midnight.

Buses are a great way to get around without using a bunch of fuel.  
Usually the local bus system has a website that can do route planning.

2008-07-06 A whole day at Greenlake

Coffee at Pete's on Greenlake again and a bunch of internet work getting ready to actively maintain this blog.  
Also added Google apps to elonn.com. And chased old email into new account.  
Walked the lake with a couple buddies and took a nap.  
Then more internet work and that's it for now.

Two batteries and a stock converter are inadequate for using this desktop "all in one" more than an hour or two a day for a day or two. Later I'll add at least one more battery, move them to under the steps and upgrade the converter to an inverter/charger.

2008-07-07 Just a day

Monday morning at Greenlake. Pete's coffee and drive up to the old house in Shoreline.  
Do a little quick electric car research and head back to Greenlake to check mail.  
Then Ballard and the Matador.

In the midst of a universal storm when it has a mind to change everything a day that just proceeds without incident can be very refreshing.

2008-07-08

Walked around Greenlake with Dave D. and his friend and canceled mail forwarding. Then walked around the lake again with Henry. Had spaghetti over at Henry's with Bob and showed up at the Solution Group late. Then drove up to the north rest area to spend the night and dump and fill tanks tomaro.

Henry made vegetarian spaghetti with smoked paprika without consulting anybody or a cook book. Turned out O.K.  
2008-07-09

Visited most of the Thrift Stores on my way back to Greenlake. Value  Village twice.  
Went to Greenlake to check mail and then to Bob's to pick up some stuff I had stored there.  
Gave Ballard a good stroll and did a little shopping, cooked dinner and camped by Greenlake.

Some thrift stores seem nicer than others but I have found the only thing that matters is if this one has something I want.

2008-07-10

Hung out at Greenlake, worked on the internet and went for Thai food with Artists.

I want to be charming. I have no idea how. So I read this: http://www.wikihow.com/Be-Charming. I was told I was charming; had charmed someone twice at first thursday. I was in unusually good form and good condition. Spiritually fit. This is clearly something that will take a lot of practice.

2008-07-11

How little I know is a constant source of enjoyment for myself and others.

\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\* end of lonn-notes blog \*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

from here on should be the weblog, lonnatic.com.

2008-11-19

wrote to mom the other day:  
I walked Hollywood Boulevard last night. No need to do that again soon.  
Not the stuff dreams are made of. At least not my dreams.  
I'm headed to Joshua Tree and Slab City. Maybe for the winter.

wrote to Ben the other day, while I was still in LA:  
Oh my god\!  
I'm in LA now so I can say that. Try to imagine it taking a long time  
to say, like each syllable got kinda stuck in my throat.

Whatever. It is beautiful here. There are ripe orange just laying on  
the sidewalk where they fell. Birds of Paradise blooming in parking  
lots and along the side of the road.

Painted the rear bumper today. And walked around a little. And read the first couple chapters of the big book again.  
I tried to go to a meeting in Yucca Valley tuesday night. A woman that asked me to help 12 step a guy in the parking lot turned out to be a real freak show and pissed me off. She did not like my swearing and turned the 12 step into a disaster by trying to get me away from the guy I was just starting to make real contact with. It took me a while to figure out why she pissed me off so much. I had to think about it a while as it was still a pretty strong resentment late the next day. I think I got so pissed off because she robbed me of the chance to work with another alchoholic, something that does not come up often on the move.

2008-12-29  
Been at Slab City since Christmas Eve. Wandered in just as the sun was setting and followed signs to "slab lows." Lows is Loners On Wheels. I had heard of them before. Probably a really good choice. Thank god stuff. A nice group of relatively sane people. The real crazies are on the other side of tank road.

I had a very nice Christmas dinner with the slab lows.   
I spent a good bit of today cleaning up files and this one in particular.

I was crazy in love with a little girl. The crazy part was she loved me too.   

"the effects of which penetrate everything I am going to do"     
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*  
\<h2\>2009\</h2\>  
\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*\*

2009-1-1

Came down off the slabs wednesday because I was out of propane. I had said I would be at the new years dinner at the lows camp. I got propane right there at the gas station in Niland. I looked up and plotted a bunch of thrift stores in Brawley and El Centro and headed south. There was a possibility I was not going back to the slabs.

At the first thrift store I was impressed by the clothes. I was dissapointed that a very nice hong cong suit was too large but I bought a shirt with a concealled button down collar and three identical vests in different colors.

I figured I would catch a meeting while in town but the first one I plotted no longer existed. Plan "B" led me to an RV park for a men's meeting. I had and address and not a lot of time to spare. There were no clues as to the location of the meeting at the closed office of the park so I started wandering. Around the back of what appeared to be the activity center I found an not quite closed door which when opened revealed a table covered in literature. Sometimes god stuff pissed me off. And I was on time.

A guy at the meeting invited me to a new years party somewhere off hiway 8\. The next day, I started looking for thrift stores after spending the night in the El Centro Walmart parking lot. I parked in the shade of a large building, the El Centro ministries building. A guy in front of the building accosted me as I stepped out of my rig. A very nice fellow that supported the recovery ministry somehow. He invited me to their new years gig so I told him I would likely be attending an AA affair. He recognized I might be attending the one at the "triangle," around the corner. "No, somewhere else" I informed him but thanked him for the tip and wished each other a good year. As I wandered away, I thought I might check out the "triangle." I find the sign and the building and I believe the doors that one needs to open both of to discover what is inside hich turns out to be a meeting in full progress. What am I to do now? I cannot turn around and leave. As I am closing the door behind me I hear my name wispered. It is the man from the meeting last night. 

As I introduce myself to the group I mention that my home group isn't the best group in Seattle and most of us don't work the best program but we are good enough. Another member declares he is a member of the best group in Seattle, the phoenix club. After the meeting as I am chatting with him another walks up to say hi. My nieghbor from the slabs\! I was concerned I had said I would be at the New Years dinner at the LOWs camp and had no way to tell them I would not. My Nieghbor said he could relay the info and my best wishes.

2008-01-03

Paid for two more days boondocking in the SKP park in Yuma, Az.

Last night it occured to me that it might be a good idea to start the day writing, with coffee rather than email. Check email later or the next day. Start the project, writing and maybe the day will result in some work getting done.

I am in the clubhouse where there is reported to be wifi but as usual, I cannot get an address. And now my verizon connection does not work. WTF?

If I start the day writing, when do I stop?

2009-01-12

55

Sammy Hagar was a 20 year old punk whos only claim to rightiousness was a claim.

Just pulled into Quartzsite, or "Q" as the veterans say. Dumped and filled tanks at Miller Park in Blythe, bought some groceries at the Albersons and filled up fuel and propane at the Flying J in Ehrenberg. Paid more for fuel at the Flying J than I would have in Quartzsite because fuel is cheaper in Arizona. I'm still learning.

When I set out on this adventure, Quartzsite was as far ahead as I was thinking and here I am. It has been just over four months and I have learned and discovered a few things. I'm not sold on RV parks just yet. Maybe in a few years but right now I feel like the month I spent in the Thousand Trails parks, as plesant an experience as it was, passed much too quickly. The four days I spent above Joshua Tree just me and the birds walking, writing, working on the rig and thinking will stick with me. And parking right in Portland and walking around Martin Luther King Junior Way, shopping for vintage clothes, drinking coffee, looking at fresh art and watching the kids; that was a good time. I may not go back to Slab City next year. Not for long anyway. Just to say hi, see who is still there. I am more interested in checking in on the restoration of the\<a href="http://www.youtube.com/watch?v=zTNuRxQaEEQ" target="none"\>North Shore Yacht club.\</a\>

Maybe I've been in the wrong parks. I have always had a good time but the time goes to quickly and I'm always the youngest guy there. Again, maybe in a few years hanging out with a bunch of retired people may be just what I want to do. Right now I want to explore a canyon, or a city, or fly my birds and work on my rig.

Tomarow I explore Quartzsite. Sometime this week I think I'll go back to Blythe and buy a sheet of plywood and come back out here and rebuild the front of my rig and remodel the bird "room." And do my rear brakes. Now that's exciting\!

2009-05-02

2010-01-05

Wow\! What a ride.  
Returned to Seattle.  
Erin  
Microsoft  
Center for Spiritual Living  
Prosperity  
Bought a Mercedes Benz SLK320  
Merry. Who knew?

I forgot about this file. This is it.

In this document is the making of my book. My life is sketched out here. As I continue to work on this, I will fill in some gaps and add some considerations. I am working on intentions now. Today, at the Better Business Breakfast at the Center for Spiritual Living, Sharon suggested longer term goals. Like 5, 10 and 20 years and made a compelling argument that longer goals are a sign of greater prosperity. OK.

So now I feel compelled to consider the rest of my life and each decade on the way.

I was led to Steve Pavolina's 11 ways to gain clarity article, so...  
Make a decision. A decision is as much if not more, deciding what not to do as what to do.  
What have I done?  
Artist  
House Painter  
Bus Driver  
Photographer  
Traveller  
Writer

I like hanging out in hot tubs in interesting places talking, listening to interesting people. And looking at beautiful women.

2010-01-06

I get too wound up when I am writing. Right now, after lunch with Ben, I want to sit and write for a couple hours. That is all I have to do right now, is sit and write for a couple hours. I think that is a perfect world thing. If all I need to do to generate an income is sit and write, what could be better than that?

2010-01-08

I am uniquely qualified to solve some pretty interesting problems.

2010-01-12

Really hurting over Merry.

I am trying to figure out, see what is next. I get that I am not going to figure it out. It is not up to me. But I want to recognize the next indicated step. I am pretty sure that it involves moving away from IT which I have learned to hate.

Who am I trying to fool? I love her. What more do I need to know?

2011-01-27

Long time ago, that stuff about Merry. Now I am seeing Sharon and thinking about it.

2010-12-23

Wow\! What a long strange trip it has been.

There is so much going on and so much I have done.  
I am making this entry in document.txt on my idisk right after the paragraph about Quartzsite.

At some point, I imagine I will fill in the blanks between from the journals and the weblog. I do write now. A lot. And read. A lot. I have discovered a spiritual life I did not know I had coming. More on that as the days go by.

Today, I am at Henry's in Tacoma. I just got here. I went to Early Birds and then out to eat with Pam and Jerry. Jerry invited me (sort of) to christmas. Pam has not. I asked Pam what they were doing for christmas and she said they were leaving town. I am not invited, even if Jerry tried. I need to get somewhere else with this. I have noticed that my phone does not ring. I cannot overlook what must be a fact, that I am not as nice as I want to be. I am not invited. I am not desired. I want to get somewhere with this. Am I OK with it? No. Do I have any idea what to do about it? If I did, I would do it. I have been. I have been working on this for all my life. Merry "unfriended" me on facebook. I noticed today during the meeting. Pam said don't take it personally. I may not take it personally, but it is me that got unfriended and not invited. I am not that kind of guy. The kind that always gets invited. That is not me. I thought it was, I think. A long time ago. Then I stopped thinking about it. Now...?

2010-12-28

Nice to have this file in rotation again. Using it as a network share on my mac, working with vi (vim)  
As usual, my notes are scattered in a few places. I carry a small notebook in my inside suit pocket, a somewhat larger book in my shoulder bag I rarely carry anymore and a larger book in my rucksack. And there is this file, possibly orphaned from other versions somewhere. This one is on my idisk. 

I have run out of money again and I am so sick of this I do not know where to begin. I "know" everything is fine, but I am tired of getting close all the time. I am so done with debt\! What do I do? I tithe, and I know that helps. I raised my mental equivalent, and I know that helps. I am developing a mental equivalent for having. That will help. But I do not know how to do this. I know that is OK, I just don't like it.

2011-01-27

More today. Cleaned up a couple of these. Of these old document.txt files. 

I am sitting in possibly the worlds most uncomfortable chair in Al Parisi's basement where I have been staying when not at Sharon's or in Tacoma for a couple months. I am not happy that I have no income other than unemployment and I am trying to be with Sharon. I need to figure this out. I will do nothing to make this happen. I am sure that I am living in a good place and have enough money to do what I want to do and am doing it now.

2011-01-28

Hmmm...  
I think I am at the end of something. I have about 100 dollars in the bank and 60 in my pocket and 40 thithe in the car and a thousand dollars in bills due now. I am going to watch how this plays out. I am already homeless. Now what?

I am basically suicidal. I am experiencing a feeling of not caring about anything. I am totally fucked financially and I know it. I have tried to change this, but reality is hard to overlook. No matter how well I do for a little while from time to time, I always slide down to losing whatever I have and end up homeless and alone. I am so tired of this I just don't care anymore. I just want out.

How many times do I have to do this shit? 

2011-01-31

I am in Tacoma. Worked for FieldNation after missing my class. Woke up with Sharon after Tango and making a map of her condo. Today, I think I decided that I would rather spend $500 dollars a month, if I had it, on a trailer and food. A nice rolling home for me and the birds would cost the equivalent of 4 or 5 months rent and provide a "permanent" solution.

I am back on the path of getting a teardrop. I am letting go of the motorhome, which has become more complex than giving it back. Maybe. Not sure yet. I am here in tacoma and have all day tomorrow before class to get it ready to try to sell. I think I will try to sell it, and if I can't, I will give it back. I cannot complete the repairs to the overhang or install carpet. Just don't have time or money. Focus on school and a trailer for me to sleep in and the birds to live in.

My plan is to get clear of Henry's. Get the motorhome and all this other shit gone. I don't need all this stuff anymore. Just me and a laptop. If I need to plug in a tool to do something, it is going to take too long to do for me to have time to do it. Nothing I want anymore needs power tools to have. I have nothing left that I ever made except my wallet, basically. Maybe a couple other things, but none of them matter. I want to get this through my head. Recognize this truth and let it be the truth. I am reaching simplicity now. 

Tango. 

2011-02-03

I am in the basement of Al's house in Ballard. Just got bird food up by K-Mart after class. I spent the afternoon with Sharon looking at internet in Northgate Mall. I could add her to my AT\&T plan. Family plan. Two iphones, tethered. Around $200 total. For another $200 I could get a 4G.

Do I want to live with her? Do I want the motorhome to turn into a bill and a large ding on my credit rating? Do I care?

