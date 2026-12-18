(function ($) {
    "use strict";
	
	var $window = $(window); 
	var $body = $('body'); 

	/* Preloader Effect */
	$window.on('load', function(){
		$(".preloader").fadeOut(600);
	});

	/* Sticky Header */	
	if($('.active-sticky-header').length){
		$window.on('resize', function(){
			setHeaderHeight();
		});

		function setHeaderHeight(){
	 		$("header.main-header").css("height", $('header .header-sticky').outerHeight());
		}	
	
		$window.on("scroll", function() {
			var fromTop = $(window).scrollTop();
			setHeaderHeight();
			var headerHeight = $('header .header-sticky').outerHeight()
			$("header .header-sticky").toggleClass("hide", (fromTop > headerHeight + 100));
			$("header .header-sticky").toggleClass("active", (fromTop > 600));
		});
	}	
	
	if($("a[href='#top']").length){
		$(document).on("click", "a[href='#top']", function() {
			$("html, body").animate({ scrollTop: 0 }, "slow");
			return false;
		});
	}

	/* testimonial Slider JS */
	if ($('.testimonial-slider').length) {
		const testimonial_slider = new Swiper('.testimonial-slider .swiper', {
			slidesPerView : 1,
			speed: 1000,
			spaceBetween: 30,
			loop: true,
			autoplay: {
				delay: 5000,
			},
			pagination: {
				el: '.testimonial-pagination',
				clickable: true,
			},
			navigation: {
				nextEl: '.testimonial-button-next',
				prevEl: '.testimonial-button-prev',
			},
			breakpoints: {
				768:{
					slidesPerView: 1,
				},
				991:{
					slidesPerView: 1,
				}
			}
		});
	}

	/* Gallert Slider JS */
	if ($('.gallery-slider').length) {
		const gallery_slider = new Swiper('.gallery-slider .swiper', {
			slidesPerView : 2,
			speed: 600,
			spaceBetween: 16,
			loop: true,
			autoplay: {
				delay: 5000,
			},
			pagination: {
				el: '.testimonial-pagination',
				clickable: true,
			},
			navigation: {
				nextEl: '.gallery-button-next',
				prevEl: '.gallery-button-prev',
			},
			breakpoints: {
				768:{
					slidesPerView: 3,
				},
				991:{
					slidesPerView: 4,
				}
			}
		});
	}

	/* Carousel tim (halaman Tentang Kami): geser otomatis, berhenti saat disentuh/di-hover, tombol jeda (WCAG 2.2.2), mati bila gerak dikurangi */
	if ($('.tf-team').length) {
		const $team = $('.tf-team');
		const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		const $count = $team.find('.tf-team-count b');
		const team_slider = new Swiper('.tf-team .swiper', {
			slidesPerView: 1.12,
			spaceBetween: 16,
			speed: 500,
			loop: true,
			grabCursor: true,
			autoplay: reduce ? false : { delay: 4200, disableOnInteraction: false, pauseOnMouseEnter: true },
			navigation: { nextEl: '.tf-team .is-next', prevEl: '.tf-team .is-prev' },
			breakpoints: { 768: { slidesPerView: 2 } },
			on: { slideChange: function (s) { $count.text('0' + (s.realIndex % 3 + 1)); } }
		});
		const $toggle = $team.find('.tf-team-toggle');
		if (reduce) { $team.addClass('is-paused'); }
		$toggle.on('click', function () {
			const paused = $team.toggleClass('is-paused').hasClass('is-paused');
			if (paused) { team_slider.autoplay.stop(); } else { team_slider.autoplay.start(); }
			$toggle.attr('aria-label', $team.data(paused ? 'play' : 'pause'));
		});
		$toggle.attr('aria-label', $team.data(reduce ? 'play' : 'pause'));
	}

	/* Skill Bar */
	if ($('.skills-progress-bar').length) {
		$('.skills-progress-bar').waypoint(function() {
			$('.skillbar').each(function() {
				$(this).find('.count-bar').animate({
				width:$(this).attr('data-percent')
				},2000);
			});
		},{
			offset: '70%'
		});
	}

	/* Youtube Background Video JS */
	if ($('#herovideo').length) {
		var myPlayer = $("#herovideo").YTPlayer();
	}

	/* Init Counter */
	if ($('.counter').length) {
		// Angka "tahun berkarya" kecil (5), jadi 3 detik terasa lambat: dipercepat jadi 0,8 detik.
		$('.counter').not('.tf-years .counter').counterUp({ delay: 6, time: 3000 });
		$('.tf-years .counter').counterUp({ delay: 6, time: 800 });
	}

	/* Image Reveal Animation */
	if ($('.reveal').length) {
        gsap.registerPlugin(ScrollTrigger);
        let revealContainers = document.querySelectorAll(".reveal");
        revealContainers.forEach((container) => {
            let image = container.querySelector("img");
            let tl = gsap.timeline({
                scrollTrigger: {
                    trigger: container,
                    toggleActions: "play none none none"
                }
            });
            tl.set(container, {
                autoAlpha: 1
            });
            tl.from(container, 1, {
                xPercent: -100,
                ease: Power2.out
            });
            tl.from(image, 1, {
                xPercent: 100,
                scale: 1,
                delay: -1,
                ease: Power2.out
            });
        });
    }

	/* Text Effect Animation */
	if ($('.text-anime-style-1').length) {
		let staggerAmount 	= 0.05,
			translateXValue = 0,
			delayValue 		= 0.5,
		   animatedTextElements = document.querySelectorAll('.text-anime-style-1');
		
		animatedTextElements.forEach((element) => {
			let animationSplitText = new SplitText(element, { type: "chars, words" });
				gsap.from(animationSplitText.words, {
				duration: 1,
				delay: delayValue,
				x: 20,
				autoAlpha: 0,
				stagger: staggerAmount,
				scrollTrigger: { trigger: element, start: "top 85%" },
				});
		});		
	}
	
	if ($('.text-anime-style-2').length && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {				
		let	 staggerAmount 		= 0.07,
			 translateXValue	= 8,
			 delayValue 		= 0.15,
			 easeType 			= "power3.out",
			 animatedTextElements = document.querySelectorAll('.text-anime-style-2');
		
		animatedTextElements.forEach((element) => {
			let animationSplitText = new SplitText(element, { type: "words" });
				gsap.from(animationSplitText.words, {
					duration: 0.9,
					delay: delayValue,
					x: translateXValue,
					autoAlpha: 0,
					stagger: staggerAmount,
					ease: easeType,
					scrollTrigger: { trigger: element, start: "top 85%"},
				});
		});		
	}
	
	if ($('.text-anime-style-3').length) {		
		let	animatedTextElements = document.querySelectorAll('.text-anime-style-3');
		
		 animatedTextElements.forEach((element) => {
			//Reset if needed
			if (element.animation) {
				element.animation.progress(1).kill();
				element.split.revert();
			}

			element.split = new SplitText(element, {
				type: "lines,words,chars",
				linesClass: "split-line",
			});
			gsap.set(element, { perspective: 400 });

			gsap.set(element.split.chars, {
				opacity: 0,
				x: "50",
			});

			element.animation = gsap.to(element.split.chars, {
				scrollTrigger: { trigger: element,	start: "top 90%" },
				x: "0",
				y: "0",
				rotateX: "0",
				opacity: 1,
				duration: 1,
				ease: Back.easeOut,
				stagger: 0.02,
			});
		});		
	}

	/* Parallaxie js */
	var $parallaxie = $('.parallaxie');
	if($parallaxie.length && ($window.width() > 991))
	{
		if ($window.width() > 768) {
			$parallaxie.parallaxie({
				speed: 0.55,
				offset: 0,
			});
		}
	}

	/* Zoom Gallery screenshot */
	$('.gallery-items').magnificPopup({
		delegate: 'a',
		type: 'image',
		closeOnContentClick: false,
		closeBtnInside: false,
		mainClass: 'mfp-with-zoom',
		image: {
			verticalFit: true,
		},
		gallery: {
			enabled: true
		},
		zoom: {
			enabled: true,
			duration: 300, // don't foget to change the duration also in CSS
			opener: function(element) {
			  return element.find('img');
			}
		}
	});

	/* Contact form validation */
	var $contactform = $("#contactForm");
	$contactform.validator({focus: false}).on("submit", function (event) {
		if (!event.isDefaultPrevented()) {
			event.preventDefault();
			submitForm();
		}
	});

	function submitForm(){
		/* Ajax call to submit form */
		$.ajax({
			type: "POST",
			url: "form-process.php",
			data: $contactform.serialize(),
			success : function(text){
				if (text === "success"){
					formSuccess();
				} else {
					submitMSG(false,text);
				}
			}
		});
	}

	function formSuccess(){
		$contactform[0].reset();
		submitMSG(true, "Message Sent Successfully!")
	}

	function submitMSG(valid, msg){
		if(valid){
			var msgClasses = "h4 text-success";
		} else {
			var msgClasses = "h4 text-danger";
		}
		$("#msgSubmit").removeClass().addClass(msgClasses).text(msg);
	}
	/* Contact form validation end */

	/* Animated Wow Js */	
	new WOW().init();

	/* Popup Video */
	// Video lokal (.mp4, mis. kartu video hero): diputar di elemen <video> dalam popup, bukan iframe.
	if ($('.popup-video[href*=".mp4"]').length) {
		$('.popup-video[href*=".mp4"]').magnificPopup({
			type: 'inline',
			mainClass: 'mfp-fade',
			removalDelay: 160,
			fixedContentPos: true,
			callbacks: {
				elementParse: function (item) {
					item.src = $('<div class="tf-mfp-video"></div>').append($('<video controls autoplay playsinline preload="auto"></video>').attr('src', item.el.attr('href')));
				},
				beforeClose: function () {
					this.content.find('video').each(function () { this.pause(); });
				}
			}
		});
	}

	if ($('.popup-video:not([href*=".mp4"])').length) {
		$('.popup-video:not([href*=".mp4"])').magnificPopup({
			type: 'iframe',
			mainClass: 'mfp-fade',
			removalDelay: 160,
			preloader: false,
			fixedContentPos: true,
			// YouTube lewat youtube-nocookie (tanpa cookie sebelum diputar), sama dengan latar hero dan Galeri.
			iframe: {
				patterns: {
					youtube: { index: 'youtube.com/', id: 'v=', src: 'https://www.youtube-nocookie.com/embed/%id%?autoplay=1&rel=0' }
				}
			}
		});
	}

	/* Service Item List Start */
	var $service_item_list = $('.service-item-list');
	if ($service_item_list.length) {
		var $service_item = $service_item_list.find('.service-item');

		if ($service_item.length) {
			$service_item.on({
				mouseenter: function () {
					if (!$(this).hasClass('active')) {
						$service_item.removeClass('active'); 
						$(this).addClass('active'); 
					}
				},
				mouseleave: function () {
					// Optional: Add logic for mouse leave if needed
				}
			});
		}
	}
	/* Service Item List End */
	
})(jQuery);