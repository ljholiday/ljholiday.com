# GDPR Compliance

[https://chatgpt.com/c/67058c08-aba8-8005-84ab-85f6cb06e966](https://chatgpt.com/c/67058c08-aba8-8005-84ab-85f6cb06e966)

\<style\>   
\#cookie-law-div {  
	z-index:10000000;  
	position:fixed;  
	bottom:3%;  
	right:2%;  
	padding:1em;  
	max-width:400px;  
	border-radius:10px;  
	background:\#fff;  
	border:1px solid rgba(0,0,0,.15);  
	font-size:15px;  
	box-shadow:rgba(23,43,99,.4) 0 7px 28px  
}  
@media (max-width:600px) {  
\#cookie-law-div {  
	border-radius:0;  
	max-width:100%;  
	right:0;  
	bottom:0  
}  
}  
\#cookie-law-div a {  
	font-size:15px;  
	text-decoration:none;  
	border-bottom:1px solid rgba(0,0,0,.5)  
}  
\#cookie-law-div a:hover {  
	opacity:.7  
}  
\#cookie-law-div p {  
	margin:0;  
	color:\#000;  
	padding-right:50px  
}  
\#cookie-law-div button {  
	position:absolute;  
	right:.5em;  
	top:20px;  
	align-self:center;  
	line-height:1;  
	color:\#fff;  
	background-color:\#000;  
	border:none;  
	opacity:.6;  
	font-size:12px;  
	cursor:pointer;  
	border-radius:50px  
}  
\#cookie-law-div button:hover {  
	opacity:1  
}  
\</style\>  
\<script\>  
cookieLaw={  
    dId:"cookie-law-div",  
    bId:"cookie-law-button",   
    iId:"cookie-law-item",  
    show:function(e) {  
	if(localStorage.getItem(cookieLaw.iId))return\!1;  
	var o=document.createElement("div"),  
	    i=document.createElement("p"),  
	    t=document.createElement("button");  
		i.innerHTML=e.msg,  
		t.id=cookieLaw.bId,  
		t.innerHTML=e.ok,  
		o.id=cookieLaw.dId,  
		o.appendChild(t),  
		o.appendChild(i),  
		document.body.insertBefore(o,  
		document.body.lastChild),  
		t.addEventListener("click", cookieLaw.hide, \!1)  
	},  
	hide:function(){  
	    document.getElementById(cookieLaw.dId).outerHTML="",  
	    localStorage.setItem(cookieLaw.iId,  
	    "1")  
	}  
},  
cookieLaw.show({  
	msg:"We use cookies to give you the best possible experience. By continuing to visit our website, you agree to the use of cookies as described in our \<a href='https://elonara.com/privacy-policy'\>Privacy Policy\</a\>",  
	ok:"x"  
});  
\</script\>

### **Add the Script Using a Custom Plugin (Advanced)**

If you prefer to maintain full control or ensure compatibility with future theme updates, you can create a custom plugin to inject the script across all sites.

1. **Create a Custom Plugin**  
   * In your WordPress installation, go to the `/wp-content/plugins/` directory and create a folder, e.g., `global-cookie-consent`.  
2. **Create a PHP File**  
   * Inside that folder, create a PHP file, e.g., `global-cookie-consent.php`, and add the following code:

`<?php`

`/*`

`Plugin Name: Global Cookie Consent Script`

`Description: Adds a cookie consent banner to all sites in the network.`

`Version: 1.0`

`Network: true`

`*/`

`function add_cookie_consent_script() {`

`?>`

   `<style>`

   `/* Your cookie consent styles */`

   `#cookie-law-div {`

     `/* styles here */`

   `}`

   `</style>`

   `<script>`

   `/* Your cookie consent script */`

   `cookieLaw={...}`

   `</script>`

`<?php`

`}`

`add_action('wp_footer', 'add_cookie_consent_script');`

3. **Activate the Plugin**  
   * Go to **Network Admin \> Plugins** and activate the plugin for the entire network.

This method will apply the cookie consent script across all sites in your multisite network without needing to edit theme files.

\>\>